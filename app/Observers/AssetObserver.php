<?php

namespace App\Observers;

use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Statuslabel;
use App\Models\StoreOrder;
use App\Models\User;
use App\Services\ArrivalAllocator;
use App\Services\AssetChangeNotifier;
use App\Services\Deployments\InventoryReconciliation;
use App\Services\Leasing\OkayToPayInventoryReceipt;
use App\Services\Settings\Preferences;
use App\Services\StoreOrderNotifier;
use App\Services\UserAgreements\PickupUpgradeAutoCreator;
use App\Services\UserAgreements\PurchaseAutoCreator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class AssetObserver
{
    /**
     * Listen to the Asset updating event. This fires automatically every time an existing asset is saved.
     *
     * @return void
     */
    public function updating(Asset $asset)
    {
        app(OkayToPayInventoryReceipt::class)->invalidate($asset);
        $attributes = $asset->getAttributes();
        $attributesOriginal = $asset->getRawOriginal();
        $same_checkout_counter = false;
        $same_checkin_counter = false;
        $restoring_or_deleting = false;

        // This is a gross hack to prevent the double logging when restoring an asset
        if (array_key_exists('deleted_at', $attributes) && array_key_exists('deleted_at', $attributesOriginal)) {
            $restoring_or_deleting = (($attributes['deleted_at'] != $attributesOriginal['deleted_at']));
        }

        if (array_key_exists('checkout_counter', $attributes) && array_key_exists('checkout_counter', $attributesOriginal)) {
            $same_checkout_counter = (($attributes['checkout_counter'] == $attributesOriginal['checkout_counter']));
        }

        if (array_key_exists('checkin_counter', $attributes) && array_key_exists('checkin_counter', $attributesOriginal)) {
            $same_checkin_counter = (($attributes['checkin_counter'] == $attributesOriginal['checkin_counter']));
        }

        // If the asset isn't being checked out or audited, log the update.
        // (Those other actions already create log entries.)
        if (array_key_exists('assigned_to', $attributes) && array_key_exists('assigned_to', $attributesOriginal)
            && ($attributes['assigned_to'] == $attributesOriginal['assigned_to'])
            && ($same_checkout_counter) && ($same_checkin_counter)
            && ((isset($attributes['next_audit_date']) ? $attributes['next_audit_date'] : null) == (isset($attributesOriginal['next_audit_date']) ? $attributesOriginal['next_audit_date'] : null))
            && ($attributes['last_checkout'] == $attributesOriginal['last_checkout']) && (! $restoring_or_deleting)) {
            $changed = [];

            foreach ($asset->getRawOriginal() as $key => $value) {
                if ((array_key_exists($key, $asset->getAttributes())) && ($asset->getRawOriginal()[$key] != $asset->getAttributes()[$key])) {
                    $changed[$key]['old'] = $asset->getRawOriginal()[$key];
                    $changed[$key]['new'] = $asset->getAttributes()[$key];
                }
            }

            if (empty($changed) || $asset->skipUpdateLog) {
                return;
            }

            $logAction = new Actionlog;
            $logAction->item_type = Asset::class;
            $logAction->item_id = $asset->id;
            $logAction->action_date = date('Y-m-d H:i:s');
            $logAction->created_at = date('Y-m-d H:i:s');
            $logAction->created_by = auth()->id();
            $logAction->log_meta = json_encode($changed);
            $logAction->logaction('update');
        }
    }

    /**
     * Listen to the Asset created event, and increment
     * the next_auto_tag_base value in the settings table when i
     * a new asset is created.
     *
     * @return void
     */
    public function created(Asset $asset)
    {
        if ($settings = Setting::getSettings()) {
            $tag = $asset->asset_tag;
            $prefix = (string) ($settings->auto_increment_prefix ?? '');
            $number = substr($tag, strlen($prefix));
            // IF - auto_increment_assets is on, AND (there is no prefix OR the prefix matches the start of the tag)
            //      AND the rest of the string after the prefix is all digits, THEN...
            if ($settings->auto_increment_assets && ($prefix == '' || strpos($tag, $prefix) === 0) && preg_match('/\d+/', $number) === 1) {
                // new way of auto-trueing-up auto_increment ID's
                $next_asset_tag = intval($number, 10) + 1;
                // we had to use 'intval' because the $number could be '01234' and
                // might get interpreted in Octal instead of decimal

                // only modify the 'next' one if it's *bigger* than the stored base
                //
                if ($next_asset_tag > $settings->next_auto_tag_base && $next_asset_tag < PHP_INT_MAX) {
                    $settings->next_auto_tag_base = $next_asset_tag;
                    $settings->save();
                }

            } else {
                // legacy method
                $settings->increment('next_auto_tag_base');
                $settings->save();
            }
        }

        $logAction = new Actionlog;
        $logAction->item_type = Asset::class; // can we instead say $logAction->item = $asset ?
        $logAction->item_id = $asset->id;
        $logAction->action_date = date('Y-m-d H:i:s');
        $logAction->created_at = date('Y-m-d H:i:s');
        $logAction->created_by = auth()->id();
        if ($asset->imported) {
            $logAction->setActionSource('importer');
        }
        $logAction->logaction('create');

        $this->markOrderItemsReceived($asset);
        $this->autoAllocateArrival($asset);
        $this->settleDisplayCheck($asset);
        $this->announceChange($asset, 'created');
    }

    /**
     * A machine that just arrived may be one somebody is waiting for.
     *
     * Deferred rather than run inline, because allocating deletes the
     * arrival record: doing that inside its own created() would pull the
     * row out from under whatever is still holding it — the CDW listener
     * creates these over the API and then reads the response, and would
     * see a failure for an allocation that actually succeeded.
     *
     * Failure is logged, never thrown. An arrival that does not allocate
     * is not broken, it is just unpaired, and the manual allocation page
     * on the orders screen is exactly where it should then show up.
     */
    private function autoAllocateArrival(Asset $asset): void
    {
        if (! app(ArrivalAllocator::class)->couldBeArrival($asset)) {
            return;
        }

        defer(function () use ($asset) {
            try {
                app(ArrivalAllocator::class)->autoAllocate($asset->fresh('model', 'status'));
            } catch (\Throwable $e) {
                Log::warning('Auto-allocation failed for asset '.$asset->id.': '.$e->getMessage());
            }
        });
    }

    /**
     * Listen to the Asset updated event. When an asset moves into a
     * deployable (Active) status, treat it as physically received on any
     * orders it belongs to.
     *
     * @return void
     */
    public function updated(Asset $asset)
    {
        if ($asset->wasChanged('status_id')) {
            $this->markOrderItemsReceived($asset);
            $this->autoCreatePurchaseIfLeaseEnd($asset);
            $this->notifyStoreOrderProgress($asset);
        }

        $justCheckedOut = $this->wasJustCheckedOutToUser($asset);

        $receiptCheckout = $asset->assigned_to && ($asset->wasChanged('assigned_to') || $asset->wasChanged('assigned_type'));
        if ($asset->wasChanged('status_id') || $receiptCheckout) {
            try {
                app(OkayToPayInventoryReceipt::class)->capture($asset);
            } catch (\Throwable $e) {
                Log::warning('Inventory receipt could not be recorded', ['asset_id' => $asset->id, 'exception' => $e]);
            }
        }

        if ($justCheckedOut) {
            $this->autoCreatePickupOnCheckout($asset);
        }

        // Handover: the checkout or the status change that completes it,
        // whichever comes last, sends the pickup and any upgrade to sign.
        if ($justCheckedOut || $asset->wasChanged('status_id')) {
            try {
                app(PickupUpgradeAutoCreator::class)->sendOnHandover($asset);
            } catch (\Throwable $e) {
                Log::error('agreement handover send failed', ['asset_id' => $asset->id, 'exception' => $e]);
            }
        }

        if ($asset->wasChanged('serial')) {
            $this->settleDisplayCheck($asset);
        }

        $this->announceChange($asset, 'updated', array_keys($asset->getChanges()));
    }

    /** A monitor waiting on a physical check is settled once its serial is on an asset. */
    private function settleDisplayCheck(Asset $asset): void
    {
        if (blank($asset->serial)) {
            return;
        }

        try {
            app(InventoryReconciliation::class)->settleDisplays($asset->serial);
        } catch (\Throwable $e) {
            Log::warning('Display check could not be settled', ['asset_id' => $asset->id, 'exception' => $e]);
        }
    }

    public function deleted(Asset $asset)
    {
        $this->announceChange($asset, 'deleted');
    }

    public function restored(Asset $asset)
    {
        $this->announceChange($asset, 'restored');
    }

    /**
     * Announce the change to the automations function app once the request
     * has finished — deferred so the save returns at its own speed and a slow
     * or unreachable listener costs the user nothing. See AssetChangeNotifier
     * for why failure is logged rather than raised.
     */
    private function announceChange(Asset $asset, string $event, array $changedColumns = []): void
    {
        defer(function () use ($asset, $event, $changedColumns) {
            app(AssetChangeNotifier::class)->notify($asset, $event, $changedColumns);
        });
    }

    /**
     * True when this save flipped `assigned_to` from "not a user" to "a
     * specific user" — i.e. a fresh checkout. Re-saves of an already
     * assigned asset, or check-ins (assigned_to → null), return false.
     */
    private function wasJustCheckedOutToUser(Asset $asset): bool
    {
        if (! $asset->wasChanged('assigned_to') && ! $asset->wasChanged('assigned_type')) {
            return false;
        }

        if ($asset->assigned_type !== User::class || ! $asset->assigned_to) {
            return false;
        }

        $previousType = $asset->getOriginal('assigned_type');
        $previousId = $asset->getOriginal('assigned_to');

        // Already assigned to the same user before this save → not a
        // new checkout.
        if ($previousType === User::class && (int) $previousId === (int) $asset->assigned_to) {
            return false;
        }

        return true;
    }

    private function autoCreatePickupOnCheckout(Asset $asset): void
    {
        try {
            app(PickupUpgradeAutoCreator::class)->ensureForCheckout($asset);
        } catch (\Throwable $e) {
            Log::error('pickup/upgrade auto-create failed', [
                'asset_id' => $asset->id,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Hand the asset to the purchase auto-creator. Wrapped in
     * try/catch so a transient failure in the agreement layer (e.g.
     * validation regression, missing config) never blocks an asset
     * status update — the status save has already committed by the
     * time this fires.
     */
    private function autoCreatePurchaseIfLeaseEnd(Asset $asset): void
    {
        try {
            app(PurchaseAutoCreator::class)->ensureFor($asset);
        } catch (\Throwable $e) {
            Log::error('purchase auto-create failed', [
                'asset_id' => $asset->id,
                'exception' => $e,
            ]);
        }
    }

    /**
     * If the asset is in a deployable status, stamp any not-yet-received
     * order line items pointing at it as received. Saving each item rolls
     * the parent order status forward via the OrderItem model events.
     *
     * @return void
     */
    private function markOrderItemsReceived(Asset $asset)
    {
        $status = $asset->status_id ? Statuslabel::find($asset->status_id) : null;

        if (! $status || (! $status->deployable && ! app(OkayToPayInventoryReceipt::class)->received($asset))) {
            return;
        }

        $items = OrderItem::where('item_type', Asset::class)
            ->where('item_id', $asset->id)
            ->whereNull('received_at')
            ->get();

        foreach ($items as $item) {
            $item->received_at = now();
            $item->save();
        }
    }

    /**
     * Listen to the Asset deleting event.
     *
     * @return void
     */
    public function deleting(Asset $asset)
    {
        app(OkayToPayInventoryReceipt::class)->invalidate($asset, force: true);
        $logAction = new Actionlog;
        $logAction->item_type = Asset::class;
        $logAction->item_id = $asset->id;
        $logAction->created_at = date('Y-m-d H:i:s');
        $logAction->action_date = date('Y-m-d H:i:s');
        $logAction->created_by = auth()->id();
        $logAction->logaction('delete');
    }

    /**
     * Listen to the Asset deleting event.
     *
     * @return void
     */
    public function restoring(Asset $asset)
    {
        $logAction = new Actionlog;
        $logAction->item_type = Asset::class;
        $logAction->item_id = $asset->id;
        $logAction->action_date = date('Y-m-d H:i:s');
        $logAction->created_at = date('Y-m-d H:i:s');
        $logAction->created_by = auth()->id();
        $logAction->logaction('restore');
    }

    /**
     * Executes every time an asset is saved.
     *
     * This matters specifically because any database fields affected here MUST already exist on
     * the assets table (and/or any related models), or related migrations WILL fail.
     *
     * For example, if there is a database migration that's a bit older and modifies an asset, if the save
     * fires before a field gets created in a later migration and that field in the later migration
     * is used in this observer, it doesn't actually exist yet and the migration will break unless we
     * use saveQuietly() in the migration which skips this observer.
     *
     * @see https://github.com/grokability/snipe-it/issues/13723#issuecomment-1761315938
     */
    public function saving(Asset $asset)
    {
        // determine if calculated eol and then calculate it - this should only happen on a new asset
        if (is_null($asset->asset_eol_date) && ! is_null($asset->purchase_date) && ($asset->model?->eol > 0)) {
            $asset->asset_eol_date = $asset->purchase_date->addMonths($asset->model->eol)->format('Y-m-d');
            $asset->eol_explicit = false;
        }

        // determine if explicit and set eol_explicit to true
        if (! is_null($asset->asset_eol_date) && ! is_null($asset->purchase_date)) {
            if ($asset->model?->eol > 0) {
                $months = (int) Carbon::parse($asset->asset_eol_date)->diffInMonths($asset->purchase_date, true);
                if ($months != $asset->model->eol) {
                    $asset->eol_explicit = true;
                }
            }
        } elseif (! is_null($asset->asset_eol_date) && is_null($asset->purchase_date)) {
            $asset->eol_explicit = true;
        }

        if ((! is_null($asset->asset_eol_date)) && (! is_null($asset->purchase_date)) && (is_null($asset->model?->eol) || ($asset->model?->eol == 0))) {
            $asset->eol_explicit = true;
        }
    }

    /**
     * The last two emails of the laptop journey. After arrival the store
     * order stops changing — the asset is what moves: inventoried, then
     * provisioned and ready for pick up. Both transitions are made by a
     * person in the asset UI, so this is where the requester hears about
     * them, matching the "email at every step" contract of the tracker.
     */
    private function notifyStoreOrderProgress(Asset $asset): void
    {
        // Read the label fresh by id: the `status` relation may still hold
        // the pre-update label on the instance the observer receives.
        $statusName = Statuslabel::find($asset->status_id)?->name;
        $event = match (true) {
            Preferences::statusMatches('status.store_journey.inventoried', $statusName) => 'inventoried',
            Preferences::statusMatches('status.store_journey.provisioned', $statusName) => 'ready',
            default => null,
        };

        $orderId = StoreOrder::idFromReference((string) $asset->order_number);
        if (! $event || $orderId === null) {
            return;
        }

        $order = StoreOrder::find($orderId);

        if ($order) {
            StoreOrderNotifier::requester($order->load('items', 'user'), $event, [
                'serials' => array_filter([(string) $asset->serial]),
            ]);
        }
    }
}
