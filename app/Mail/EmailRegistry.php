<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use App\Notifications\AcceptanceItemAcceptedNotification;
use App\Notifications\AcceptanceItemAcceptedToUserNotification;
use App\Notifications\AcceptanceItemDeclinedNotification;
use App\Notifications\CheckinAccessoryNotification;
use App\Notifications\CheckinAssetNotification;
use App\Notifications\CheckinComponentNotification;
use App\Notifications\CheckinLicenseSeatNotification;
use App\Notifications\CheckoutAccessoryNotification;
use App\Notifications\CheckoutAssetNotification;
use App\Notifications\CheckoutComponentNotification;
use App\Notifications\CheckoutConsumableNotification;
use App\Notifications\CheckoutLicenseSeatNotification;
use App\Notifications\CurrentInventory;
use App\Notifications\ExpectedCheckinAdminNotification;
use App\Notifications\ExpectedCheckinNotification;
use App\Notifications\FirstAdminNotification;
use App\Notifications\InventoryAlert;
use App\Notifications\RequestAssetCancelation;
use App\Notifications\RequestAssetNotification;
use App\Notifications\WelcomeNotification;
use App\Services\Leasing\LessorGuard;
use App\Services\Leasing\OkayToPay;
use App\Services\Leasing\OkayToPayFlow;
use App\Services\Teams\ReportCard;
use App\Services\Teams\TeamsCard;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Notification;

/**
 * The single source of truth for every email Snipe-IT can send, used by the
 * Settings → Emails CMS (App\Http\Controllers\EmailsController). Each entry
 * carries display metadata, the merge variables an admin may reference, and a
 * factory that builds the real Mailable from throwaway sample data
 * (App\Mail\EmailSampleData) so it can be previewed exactly as recipients see
 * it.
 *
 * Phase A only reads this for the preview hub. Later phases hang subject
 * (B) and body (C/D, via lightncandy) overrides off the same keys, stored in
 * the email_templates table.
 */
class EmailRegistry
{
    /** Ordered category key => display label. */
    public static function categories(): array
    {
        return [
            'checkout' => 'Checkout',
            'checkin' => 'Checkin',
            'acceptance' => 'Acceptance & reminders',
            'requests' => 'Requests',
            'reports' => 'Reports & alerts',
            'agreements' => 'User Agreements',
            'store' => 'Store & procurement',
            'account' => 'Account & user',
        ];
    }

    /**
     * Every registered email, in display order.
     *
     * @return array<int, array{key:string, category:string, label:string, description:string, merge_vars:array<string,string>, factory?:callable, notification?:callable, configurable_recipients?:bool, configurable_cc?:bool}>
     */
    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $routing = self::routing();

        return array_map(
            fn ($entry) => $entry + ($routing[$entry['key']] ?? []) + self::DEFAULT_ROUTING,
            self::definitions()
        );
    }

    /**
     * Every registered email as declared, before delivery routing is folded in.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function definitions(): array
    {
        return [
            // ---- Checkout ----
            [
                'key' => 'checkout.asset',
                'category' => 'checkout',
                'label' => 'Asset checked out',
                'description' => 'Sent to the person an asset is checked out to.',
                'merge_vars' => ['target' => 'Recipient name', 'item' => 'The asset', 'admin' => 'Who checked it out', 'note' => 'Checkout note'],
                'factory' => fn (EmailSampleData $s) => new CheckoutAssetMail($s->asset(), $s->recipient(), $s->admin(), null, 'Welcome to your new device.'),
            ],
            [
                'key' => 'checkout.accessory',
                'category' => 'checkout',
                'label' => 'Accessory checked out',
                'description' => 'Sent when an accessory is checked out to a user.',
                'merge_vars' => ['target' => 'Recipient name', 'item' => 'The accessory', 'admin' => 'Who checked it out'],
                'factory' => fn (EmailSampleData $s) => new CheckoutAccessoryMail($s->accessory(), $s->recipient(), $s->admin(), null, 'Issued at the help desk.'),
            ],
            [
                'key' => 'checkout.component',
                'category' => 'checkout',
                'label' => 'Component checked out',
                'description' => 'Sent when a component (RAM, drive, etc.) is checked out.',
                'merge_vars' => ['target' => 'Recipient name', 'item' => 'The component'],
                'factory' => fn (EmailSampleData $s) => new CheckoutComponentMail($s->component(), $s->asset(), $s->admin(), null, 'Installed during upgrade.'),
            ],
            [
                'key' => 'checkout.consumable',
                'category' => 'checkout',
                'label' => 'Consumable checked out',
                'description' => 'Sent when a consumable is issued to a user.',
                'merge_vars' => ['target' => 'Recipient name', 'item' => 'The consumable'],
                'factory' => fn (EmailSampleData $s) => new CheckoutConsumableMail($s->consumable(), $s->recipient(), $s->admin(), null, 'Picked up from stores.'),
            ],
            [
                'key' => 'checkout.license',
                'category' => 'checkout',
                'label' => 'License checked out',
                'description' => 'Sent when a license seat is assigned to a user.',
                'merge_vars' => ['target' => 'Recipient name', 'license' => 'The license'],
                'factory' => fn (EmailSampleData $s) => new CheckoutLicenseMail($s->licenseSeat(), $s->recipient(), $s->admin(), null, 'Your software license is ready.'),
            ],
            [
                'key' => 'checkout.bulk_asset',
                'category' => 'checkout',
                'label' => 'Bulk asset checkout',
                'description' => 'Sent once when several assets are checked out to a user at the same time.',
                'merge_vars' => ['target' => 'Recipient name', 'assets' => 'The assets', 'admin' => 'Who checked them out'],
                'factory' => fn (EmailSampleData $s) => new BulkAssetCheckoutMail($s->assets(), $s->recipient(), $s->admin(), 'Jun 02, 2026', '', 'Onboarding kit.'),
            ],

            // ---- Checkin ----
            [
                'key' => 'checkin.asset',
                'category' => 'checkin',
                'label' => 'Asset checked in',
                'description' => 'Sent to the user an asset was returned from.',
                'merge_vars' => ['target' => 'Recipient name', 'item' => 'The asset'],
                'factory' => fn (EmailSampleData $s) => new CheckinAssetMail($s->asset(), $s->recipient(), $s->admin(), 'Returned in good condition.'),
            ],
            [
                'key' => 'checkin.accessory',
                'category' => 'checkin',
                'label' => 'Accessory checked in',
                'description' => 'Sent when an accessory is returned.',
                'merge_vars' => ['target' => 'Recipient name', 'item' => 'The accessory'],
                'factory' => fn (EmailSampleData $s) => new CheckinAccessoryMail($s->accessory(), $s->recipient(), $s->admin(), 'Returned to the help desk.'),
            ],
            [
                'key' => 'checkin.component',
                'category' => 'checkin',
                'label' => 'Component checked in',
                'description' => 'Sent when a component is checked back in.',
                'merge_vars' => ['target' => 'Recipient name', 'item' => 'The component'],
                'factory' => fn (EmailSampleData $s) => new CheckinComponentMail($s->component(), $s->asset(), $s->admin(), 'Removed during decommission.'),
            ],
            [
                'key' => 'checkin.license',
                'category' => 'checkin',
                'label' => 'License checked in',
                'description' => 'Sent when a license seat is released.',
                'merge_vars' => ['target' => 'Recipient name', 'license' => 'The license'],
                'factory' => fn (EmailSampleData $s) => new CheckinLicenseMail($s->licenseSeat(), $s->recipient(), $s->admin(), 'Seat freed up.'),
            ],

            // ---- Acceptance & reminders ----
            [
                'key' => 'acceptance.response',
                'category' => 'acceptance',
                'label' => 'Acceptance response (to initiator)',
                'description' => 'Sent to the admin who initiated a checkout when the user accepts or declines.',
                'merge_vars' => ['item' => 'The item', 'assignedTo' => 'Who responded'],
                'factory' => fn (EmailSampleData $s) => new CheckoutAcceptanceResponseMail($s->acceptance(), $s->admin(), true),
            ],
            [
                'key' => 'acceptance.unaccepted_reminder',
                'category' => 'acceptance',
                'label' => 'Unaccepted asset reminder',
                'description' => 'Reminds a user to accept items still awaiting their acceptance.',
                'merge_vars' => ['count' => 'How many items', 'assigned_to' => 'Recipient name'],
                'factory' => fn (EmailSampleData $s) => new UnacceptedAssetReminderMail($s->acceptance(), 2),
            ],

            // ---- Reports & alerts ----
            // These go to admins (the global Setting::alert_email list by default).
            // configurable_recipients exposes a per-email Recipients field so each
            // report can be routed to its own audience.
            [
                'key' => 'report.expiring_assets',
                'category' => 'reports',
                'label' => 'Expiring assets report',
                'description' => 'Scheduled digest of assets with warranties/leases expiring soon.',
                'merge_vars' => ['assets' => 'Expiring assets', 'threshold' => 'Day threshold'],
                'configurable_recipients' => true,
                'factory' => fn (EmailSampleData $s) => new ExpiringAssetsMail($s->assets(), 60),
            ],
            [
                'key' => 'report.expiring_licenses',
                'category' => 'reports',
                'label' => 'Expiring licenses report',
                'description' => 'Scheduled digest of licenses expiring soon.',
                'merge_vars' => ['licenses' => 'Expiring licenses', 'threshold' => 'Day threshold'],
                'configurable_recipients' => true,
                'factory' => fn (EmailSampleData $s) => new ExpiringLicenseMail($s->licenses(), 60),
            ],
            [
                'key' => 'report.upcoming_audits',
                'category' => 'reports',
                'label' => 'Upcoming audits report',
                'description' => 'Scheduled digest of assets due for audit.',
                'merge_vars' => ['assets' => 'Assets due', 'threshold' => 'Day threshold', 'total' => 'Total count'],
                'configurable_recipients' => true,
                'factory' => fn (EmailSampleData $s) => new SendUpcomingAuditMail($s->assets(), 30, 3),
            ],
            [
                'key' => 'report.contract_renewal',
                'category' => 'reports',
                'label' => 'Contract renewal alert',
                'description' => 'Alerts when contracts are 30/14 days out or expired. Per-contract admin_user wins; this list is the fallback.',
                'merge_vars' => ['contracts' => 'Contracts', 'window' => 'Alert window'],
                'configurable_recipients' => true,
                'factory' => fn (EmailSampleData $s) => new ContractRenewalAlertMail($s->contracts(), '30d'),
            ],
            [
                'key' => 'report.procurement_actions',
                'category' => 'reports',
                'label' => 'Procurement — waiting on us',
                'description' => 'Weekday-morning list of store orders waiting for review, approved orders not yet sent to the vendor, quotes not yet confirmed, and vendor changes to answer. Repeats every open item until it moves. Teams only — it has no email form.',
                'merge_vars' => [],
            ],
            // Notification-channel reports — recipient-configurable + previewable.
            // They render through the notification path (no subject/body editing).
            [
                'key' => 'report.expected_checkin',
                'category' => 'reports',
                'label' => 'Expected checkin report',
                'description' => 'Daily admin digest of assets due for check-in soon.',
                'merge_vars' => ['rows' => 'Rows (asset_tag, name, assigned_to, expected_checkin)', 'assets' => 'Asset objects'],
                'configurable_recipients' => true,
                'notification' => fn (EmailSampleData $s) => [new ExpectedCheckinAdminNotification($s->assets()), $s->notifiable()],
            ],
            [
                'key' => 'report.low_inventory',
                'category' => 'reports',
                'label' => 'Low inventory report',
                'description' => 'Alert when consumables/accessories fall below their minimum quantity. Toners are grouped by printer model.',
                'merge_vars' => ['groups' => 'Printer-model groups (model_name, manufacturer, printers_count, items)', 'items' => 'Flat low-stock rows (name, type, remaining, min_amt)', 'count' => 'Number of low items', 'threshold' => 'Alert threshold'],
                'configurable_recipients' => true,
                'notification' => fn (EmailSampleData $s) => [new InventoryAlert($s->lowInventoryItems(), 5), $s->notifiable()],
            ],

            // ---- User Agreements ----
            [
                'key' => 'agreement.signature_request',
                'category' => 'agreements',
                'label' => 'Agreement signature request',
                'description' => 'Sent to a user asking them to sign a pickup/upgrade/purchase agreement.',
                'merge_vars' => ['agreement' => 'The agreement', 'faculty_name' => 'Recipient name', 'asset_tag' => 'Asset tag'],
                'factory' => fn (EmailSampleData $s) => new UserAgreementSignatureRequestMail($s->userAgreement('pickup')),
            ],
            [
                'key' => 'agreement.pickup_accepted',
                'category' => 'agreements',
                'label' => 'Laptop pickup scheduling',
                'description' => 'Sent after a pickup agreement is accepted, including when the optional PDF copy is unchecked. Set the booking URL here; subject and body are editable below.',
                'merge_vars' => ['assigned_to' => 'Recipient', 'item_tag' => 'Asset tag', 'item_model' => 'Model', 'item_serial' => 'Serial', 'accepted_date' => 'Acceptance date', 'intro_text' => 'Confirmation', 'booking_url' => 'Pickup booking URL'],
                'options' => [
                    ['name' => 'booking_url', 'type' => 'url', 'label' => 'Pickup booking URL', 'config' => 'forms.pickup_auto_create.booking_url', 'help' => 'HTTPS scheduling link included after acceptance. Blank uses the deployment default.'],
                ],
                'notification' => fn (EmailSampleData $s) => [new AcceptanceItemAcceptedToUserNotification(array_merge($s->acceptanceParams(), ['pickup_agreement' => true])), $s->recipient()],
            ],
            [
                'key' => 'agreement.signature_reminder',
                'category' => 'agreements',
                'label' => 'Agreement signature reminder',
                'description' => 'Follow-up reminder to sign an outstanding agreement.',
                'merge_vars' => ['agreement' => 'The agreement', 'faculty_name' => 'Recipient name'],
                'factory' => fn (EmailSampleData $s) => new UserAgreementSignatureReminderMail($s->userAgreement('pickup'), 1),
            ],
            [
                'key' => FacultyProgramSubmissionMail::KEY,
                'category' => 'agreements',
                'label' => 'Faculty Laptop Program application',
                'description' => 'Sent to the program when a faculty member submits or edits the intake form. Recipients default to the device and asset admin lists.',
                'merge_vars' => ['pickup' => 'The application', 'buyout' => 'Their buyout agreement, if they chose one', 'applicant' => 'Who applied', 'asset' => 'Their current laptop', 'updated' => 'Whether this replaces an earlier submission'],
                'factory' => fn (EmailSampleData $s) => new FacultyProgramSubmissionMail($s->userAgreement('pickup')),
                'configurable_recipients' => true,
            ],

            // ---- Acceptance responses (notification-channel; preview-only) ----
            [
                'key' => 'acceptance.accepted_admin',
                'category' => 'acceptance',
                'label' => 'Item accepted (to admin)',
                'description' => 'Sent to the admin when a user accepts an item.',
                'merge_vars' => ['assigned_to' => 'User', 'item_name' => 'Item name', 'item_tag' => 'Asset tag', 'item_model' => 'Model', 'item_serial' => 'Serial', 'item_status' => 'Status', 'company_name' => 'Company', 'qty' => 'Quantity', 'note' => 'Note', 'accepted_date' => 'Accepted date', 'intro_text' => 'Intro line'],
                'notification' => fn (EmailSampleData $s) => [new AcceptanceItemAcceptedNotification($s->acceptanceParams()), $s->notifiable()],
            ],
            [
                'key' => 'acceptance.accepted_user',
                'category' => 'acceptance',
                'label' => 'Item accepted (to user)',
                'description' => 'Confirmation sent to the user who accepted an item.',
                'merge_vars' => ['assigned_to' => 'User', 'item_name' => 'Item name', 'item_tag' => 'Asset tag', 'item_model' => 'Model', 'item_serial' => 'Serial', 'item_status' => 'Status', 'company_name' => 'Company', 'qty' => 'Quantity', 'note' => 'Note', 'accepted_date' => 'Accepted date', 'intro_text' => 'Intro line'],
                'notification' => fn (EmailSampleData $s) => [new AcceptanceItemAcceptedToUserNotification($s->acceptanceParams()), $s->recipient()],
            ],
            [
                'key' => 'acceptance.declined',
                'category' => 'acceptance',
                'label' => 'Item declined',
                'description' => 'Sent to the admin when a user declines an item.',
                'merge_vars' => ['assigned_to' => 'User', 'item_name' => 'Item name', 'item_tag' => 'Asset tag', 'item_model' => 'Model', 'item_serial' => 'Serial', 'item_status' => 'Status', 'company_name' => 'Company', 'qty' => 'Quantity', 'note' => 'Note', 'declined_date' => 'Declined date', 'intro_text' => 'Intro line'],
                'notification' => fn (EmailSampleData $s) => [new AcceptanceItemDeclinedNotification($s->acceptanceParams()), $s->notifiable()],
            ],

            // ---- Requests (notification-channel; preview-only) ----
            [
                'key' => 'request.asset',
                'category' => 'requests',
                'label' => 'Asset requested',
                'description' => 'Sent when a user requests an asset.',
                'merge_vars' => ['item' => 'Item (item.display_name, item.asset_tag)', 'requested_by' => 'Requester (requested_by.display_name)', 'requested_date' => 'Requested date', 'qty' => 'Quantity', 'note' => 'Note', 'last_checkout' => 'Last checkout', 'expected_checkin' => 'Expected checkin'],
                'notification' => fn (EmailSampleData $s) => [new RequestAssetNotification($s->requestParams()), $s->notifiable()],
            ],
            [
                'key' => 'request.cancel',
                'category' => 'requests',
                'label' => 'Asset request canceled',
                'description' => 'Sent when a user cancels an asset request.',
                'merge_vars' => ['item' => 'Item (item.display_name, item.asset_tag)', 'requested_by' => 'Requester (requested_by.display_name)', 'requested_date' => 'Requested date', 'qty' => 'Quantity', 'note' => 'Note', 'last_checkout' => 'Last checkout', 'expected_checkin' => 'Expected checkin'],
                'notification' => fn (EmailSampleData $s) => [new RequestAssetCancelation($s->requestParams()), $s->notifiable()],
            ],
            [
                'key' => 'request.asset_buyout',
                'category' => 'requests',
                'label' => 'Lease buyout request',
                'description' => 'Sent to a leased asset\'s lessor when an admin clicks "Request Buyout" on the asset detail page. Recipients are not editable here — the email names one lessor\'s contract and device, so it goes to that lessor\'s contact email plus the extra addresses on that Supplier record ("Lease contact emails" on Suppliers → edit) and nowhere else. CC set here replaces the built-in team CC list (the assigned end user and the requesting admin are always CC\'d as well).',
                'merge_vars' => ['asset' => 'The leased asset (asset.asset_tag, asset.serial)', 'lease' => 'Lease facts (lease.contract_id, lease.end_date, lease.buyout_cost)', 'lessor' => 'The lessor (lessor.name)', 'requester' => 'Admin who requested it (requester.full_name)'],
                'configurable_cc' => true,
                'factory' => fn (EmailSampleData $s) => new AssetBuyoutRequestMail($s->asset(), $s->admin()),
            ],
            [
                'key' => 'request.asset_buyout_process',
                'category' => 'requests',
                'label' => 'Lease buyout processing — known cost',
                'defaults' => fn () => ['cc' => implode(',', EmailTemplate::ccFor('request.asset_buyout', config('leasing.buyout_request_cc')))],
                'description' => 'Starts the buyout thread when a cost is recorded. Asks the assigned buyer to accept their purchase agreement and the lessor to arrange invoicing. To is restricted to this lessor; the buyer and requester are always copied. An empty CC uses the Lease buyout request CC list. A request does not approve a charge or complete the buyout.',
                'merge_vars' => ['asset' => 'Asset (asset.asset_tag, asset.serial)', 'lease' => 'Lease facts', 'lessor' => 'Lessor', 'requester' => 'Requester', 'buyer' => 'Assigned buyer (buyer.full_name)', 'buyout' => 'Tracked buyout', 'recorded_cost' => 'Recorded total cost', 'buyer_cost' => 'Buyer share to accept', 'accepted' => 'Whether the matching agreement is already signed', 'acceptance_url' => 'Buyer purchase agreement signing link'],
                'configurable_cc' => true,
                'factory' => function (EmailSampleData $s) {
                    $buyout = $s->buyout();
                    $agreement = $s->userAgreement('purchase');
                    $agreement->checkout_acceptance_id = 123;
                    $buyout->setRelation('agreement', $agreement);

                    return new AssetBuyoutProcessingMail($buyout->asset, $s->admin(), $buyout);
                },
            ],
            [
                'key' => 'request.lease_pickup',
                'category' => 'requests',
                'label' => 'Lease return pickup request',
                'description' => 'Sent to a lessor when devices waiting to go back are bundled with "Request pickup" on the decommissioning lane. It lists every device with its lease schedule, the preferred dates and the site details, and attaches the list as a CSV. Recipients are not editable here — it goes to that lessor\'s contact email plus the "Lease contact emails" on that Supplier record. CC set here replaces the built-in team CC list (the requesting admin is always CC\'d as well).',
                'merge_vars' => ['pickup' => 'The pickup (pickup.id, pickup.preferred_dates, pickup.notes)', 'assets' => 'The devices (asset_tag, serial, lease_contract_id)', 'schedules' => 'Device count per lease schedule', 'lessor' => 'The lessor (lessor.name)', 'requester' => 'Admin who requested it (requester.full_name)', 'siteDetails' => 'Standing site details'],
                'configurable_cc' => true,
                'factory' => fn (EmailSampleData $s) => new LeasePickupRequestMail($s->leasePickup()),
            ],
            [
                'key' => 'request.lease_pickup_receiving',
                'category' => 'requests',
                'label' => 'Lease return pickup — heads-up to Receiving',
                'description' => 'Sent to Receiving when a lessor\'s booking (date, window, load number) is recorded on a pickup, and again if the booking changes. It lists the devices and where they wait, attaches the list as a CSV, and asks for the signed pickup document back. Recipients default to LEASING_PICKUP_RECEIVING_TO; with none set, nothing is sent. CC defaults to the pickup request team list, and whoever recorded the booking is always CC\'d.',
                'merge_vars' => ['pickup' => 'The pickup (pickup.id, pickup.load_number, pickup.scheduled_date, pickup.scheduled_window)', 'assets' => 'The devices (asset_tag, serial, lease_contract_id)', 'when' => 'Date and window, written out', 'locations' => 'Device count per holding room', 'lessor' => 'The lessor (lessor.name)', 'updated' => 'True when this replaces an earlier notice'],
                'configurable_recipients' => true,
                'configurable_cc' => true,
                'factory' => fn (EmailSampleData $s) => new LeasePickupReceivingMail($s->leasePickup(true)),
            ],
            [
                'key' => 'request.disposal_run_receiving',
                'category' => 'requests',
                'label' => 'Recycling and donation pickup — heads-up to Receiving',
                'description' => 'Sent to Receiving when a recycling or donation pickup run gets a date, and again if the date, time, collector or reference changes. It lists how many of each model are going and where they wait. Recipients default to LEASING_PICKUP_RECEIVING_TO; with none set, nothing is sent. CC defaults to the pickup request team list, and whoever saved the booking is always CC\'d.',
                'merge_vars' => ['run' => 'The run (run.id, run.collector, run.reference, run.scheduled_date, run.scheduled_window)', 'assets' => 'The devices (asset_tag, serial)', 'when' => 'Date and time, written out', 'count' => 'How many devices', 'locations' => 'Device count per room', 'models' => 'Device count per model', 'sender' => 'Who saved the booking (sender.full_name)', 'updated' => 'True when this replaces an earlier notice'],
                'configurable_recipients' => true,
                'configurable_cc' => true,
                'factory' => fn (EmailSampleData $s) => new DisposalRunReceivingMail($s->disposalRun(), $s->admin()),
            ],
            [
                'key' => 'request.asset_buyout_payroll',
                'category' => 'requests',
                'label' => 'Lease buyout payroll deduction',
                'description' => 'Sent to payroll when a buyer approves a buyout, with the lessor quote, the device and the amount to deduct. Skipped when the buyout is settled by invoice or other means, and when no recipients are set here or in BUYOUT_PAYROLL_TO. The buyer is always CC\'d as well.',
                'merge_vars' => ['buyout' => 'The buyout (buyout.approved_at, buyout.quoted_at)', 'buyer_name' => 'The buyer', 'buyer' => 'The buyer (buyer.email, buyer.employee_num)', 'amounts' => 'Formatted amounts (amounts.deduction, amounts.quote, amounts.quote_total, amounts.ecu)', 'asset' => 'The device (asset.asset_tag, asset.serial)', 'lease' => 'Lease facts (lease.contract_id, lease.end_date)', 'lessor' => 'The lessor (lessor.name)'],
                'configurable_recipients' => true,
                'configurable_cc' => true,
                'factory' => fn (EmailSampleData $s) => new AssetBuyoutPayrollMail($s->buyout()),
            ],
            [
                'key' => 'request.asset_buyout_invoice',
                'category' => 'requests',
                'label' => 'Lease buyout invoice request',
                'description' => 'Sent to accounts receivable when the buyer of a buyout settled by invoice signs their purchase agreement — someone no longer on payroll, for example after their final pay. Carries the signed agreement and the amount to invoice. Skipped when no recipients are set here or in BUYOUT_INVOICE_TO. The buyer is always CC\'d as well.',
                'merge_vars' => ['buyout' => 'The buyout (buyout.approved_at, buyout.quoted_at)', 'buyer_name' => 'The buyer', 'buyer' => 'The buyer (buyer.email, buyer.employee_num)', 'amounts' => 'Formatted amounts (amounts.deduction, amounts.quote, amounts.quote_total, amounts.ecu)', 'asset' => 'The device (asset.asset_tag, asset.serial)', 'lease' => 'Lease facts (lease.contract_id, lease.end_date)', 'lessor' => 'The lessor (lessor.name)'],
                'configurable_recipients' => true,
                'configurable_cc' => true,
                'factory' => fn (EmailSampleData $s) => new AssetBuyoutPayrollMail($s->buyout(), true),
            ],

            // ---- Account & user (notification-channel; preview-only) ----
            // ---- Store & procurement ----
            [
                'key' => 'store.requested',
                'category' => 'store',
                'label' => 'Store order received',
                'description' => 'Sent to the requester the moment they place a store order. CC defaults to the procurement admin lists.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order (items, notes)'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder(), 'requested'),
                'configurable_cc' => true,
            ],
            [
                'key' => 'store.approved',
                'category' => 'store',
                'label' => 'Store order approved',
                'description' => 'Sent to the requester when procurement approves their order.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder('approved'), 'approved'),
            ],
            [
                'key' => 'store.declined',
                'category' => 'store',
                'label' => 'Store order declined',
                'description' => 'Sent to the requester when an order is declined, including the reviewer\'s note.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order', 'note' => 'Reviewer note'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder('declined'), 'declined'),
            ],
            [
                'key' => 'store.ordered',
                'category' => 'store',
                'label' => 'Store order placed with vendor',
                'description' => 'Sent to the requester when their order request goes to the vendor.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder('ordered'), 'ordered'),
            ],
            [
                'key' => 'store.quoted',
                'category' => 'store',
                'label' => 'Store quote received',
                'description' => 'Sent to the requester when the vendor quote is first recorded, before purchase confirmation.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order and vendor quote'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder('ordered'), 'quoted'),
            ],
            [
                'key' => 'store.confirmed',
                'category' => 'store',
                'label' => 'Store purchase confirmed',
                'description' => 'Sent to the requester when procurement first confirms the purchase.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order and vendor quote'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder('ordered'), 'confirmed'),
            ],
            [
                'key' => 'store.shipped',
                'category' => 'store',
                'label' => 'Store order shipped',
                'description' => 'Sent to the requester when the vendor\'s shipping webhook fires, with the tracking number.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order', 'tracking' => 'Tracking number'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder('ordered'), 'shipped', ['tracking' => '1Z999AA10123456784']),
            ],
            [
                'key' => 'store.arrived',
                'category' => 'store',
                'label' => 'Store order arrived',
                'description' => 'Sent to the requester when their order arrives on campus.',
                'merge_vars' => ['target' => 'Requester', 'order' => 'The order', 'serials' => 'Serial numbers'],
                'factory' => fn (EmailSampleData $s) => new StoreOrderStatusMail($s->storeOrder('ordered'), 'arrived', ['serials' => ['C02ABC123DEF']]),
            ],
            [
                'key' => 'store.vendor_order',
                'category' => 'store',
                'label' => 'Vendor order request (to reps)',
                'description' => 'The order request emailed to the vendor\'s reps from the queue. Recipients default to the supplier\'s order email list; CC defaults to the procurement admin lists.',
                'merge_vars' => ['orders' => 'The orders (lines with CDW/MFR part numbers)', 'references' => 'Store order references', 'supplier' => 'The vendor'],
                'factory' => fn (EmailSampleData $s) => new StoreVendorOrderMail(collect([$s->storeOrder('approved'), $s->storeOrder('approved', 482)])),
                'configurable_recipients' => true,
                'configurable_cc' => true,
            ],
            [
                'key' => 'deployments.wave_announcement',
                'category' => 'store',
                'label' => 'Wave announcement (to the people in it)',
                'description' => 'The note sent to everyone in a deployment wave — the annual Faculty Laptop Program invitation, or advance warning of a swap. Subject and body are composed per send on the wave page and rendered against each person\'s own device; this entry is here so the layout can be previewed.',
                'merge_vars' => ['recipient' => 'The person', 'device' => 'Their device in the wave', 'lease_end' => 'When its lease ends', 'wave' => 'The wave', 'form_url' => 'The faculty program form'],
                'factory' => fn (EmailSampleData $s) => $s->waveAnnouncement(),
            ],
            [
                'key' => 'procurement.vendor_order',
                'category' => 'store',
                'label' => 'Vendor order (to reps)',
                'description' => 'The order emailed to the vendor\'s reps from the order page — one vendor order under its purchase order, agreed prices, not an estimate. Recipients default to the supplier\'s order email list; CC defaults to the procurement admin lists.',
                'merge_vars' => ['order' => 'The purchase order (account, quote, totals)', 'lines' => 'The lines being ordered', 'reference' => 'The purchase order number', 'supplier' => 'The vendor'],
                // Marked [TEST]: a sample sent to a real rep must never read as an order to place.
                'factory' => fn (EmailSampleData $s) => new RequisitionVendorOrderMail($s->vendorOrder(), test: true),
                'configurable_recipients' => true,
                'configurable_cc' => true,
            ],
            [
                'key' => 'procurement.quote_accepted',
                'category' => 'store',
                'label' => 'Quote accepted (to reps)',
                'description' => 'Our acceptance of the vendor\'s final quote — the order email again, lines at the quoted prices, CSV and purchase order attached, asking them to place it. Goes to the same reps and copies as the order itself.',
                'merge_vars' => ['order' => 'The purchase order (account, quote, totals)', 'lines' => 'The lines being ordered, at the quoted prices', 'reference' => 'The purchase order number', 'supplier' => 'The vendor'],
                'factory' => fn (EmailSampleData $s) => new PurchaseOrderQuoteAcceptanceMail($s->vendorOrder()),
            ],
            [
                'key' => 'procurement.eta_request',
                'category' => 'store',
                'label' => 'ETA request (to reps)',
                'description' => 'Asks the vendor\'s reps when an order\'s outstanding lines will arrive, from the order page or the API. Lists only the lines not yet received. Recipients default to the supplier\'s order email list; CC defaults to the device team contact list, plus the sender, who also gets the replies. The subject may use {{reference}} (the vendor\'s order number, else ours).',
                'merge_vars' => ['order' => 'The order', 'reference' => 'The vendor\'s order number, else ours', 'purchase_order' => 'The purchase order number', 'lines' => 'Lines still to arrive', 'note' => 'What the sender added', 'sender' => 'Who sent it', 'supplier' => 'The vendor'],
                'factory' => fn (EmailSampleData $s) => new OrderEtaRequestMail($s->vendorOrder()),
                'configurable_recipients' => true,
                'configurable_cc' => true,
            ],

            [
                'key' => 'procurement.okay_to_pay',
                'category' => 'store',
                'label' => 'OK to pay (to lessor)',
                'description' => 'Our approval-to-pay for one vendor invoice on a lease schedule, sent to the lessor as the invoice lands instead of waiting for its approval letter. Sends as soon as the invoice matches its order. One that does not match is held and announced in Teams, and sends once approved in the Invoice Approval Queue. Everything about it is set here.',
                'merge_vars' => ['invoice' => 'The invoice (invoice.invoice_number, invoice.invoice_date)', 'order' => 'The order it bills', 'supplier' => 'The vendor', 'schedule' => 'The lease schedule', 'lines' => 'Billed lines (description, quantity, serial, amount)', 'amounts' => 'Formatted totals (amounts.subtotal, amounts.gst, amounts.total)', 'signature' => 'Who it is from'],
                'configurable_recipients' => true,
                'configurable_cc' => true,
                'defaults' => fn () => ['recipients' => config('leasing.okp_to'), 'cc' => config('leasing.okp_cc')],
                'lessor' => fn () => OkayToPay::lessor(),
                'options' => [
                    ['name' => 'lessor', 'type' => 'lessor', 'label' => 'Lessor', 'config' => 'leasing.okp_lessor', 'help' => 'Only this lessor\'s invoices get an OK to pay, and nobody outside the university but this lessor may receive it.'],
                    ['name' => 'mode', 'type' => 'select', 'label' => 'Sending', 'config' => 'leasing.okp_mode', 'choices' => [
                        'auto' => 'On — send when the invoice matches',
                        'review' => 'Only when approved in the Invoice Approval Queue',
                        'off' => 'Off — nothing is queued or sent',
                    ], 'help' => 'Whether the OK to pay goes out by itself.'],
                    ['name' => 'acceptance_mode', 'type' => 'select', 'label' => trans('admin/purchase-orders/general.okp_receipt_mode'), 'config' => 'leasing.okp_acceptance_mode', 'choices' => [
                        'explicit' => trans('admin/purchase-orders/general.okp_receipt_mode_explicit'),
                        'inventory' => trans('admin/purchase-orders/general.okp_receipt_mode_inventory'),
                    ], 'help' => trans('admin/purchase-orders/general.okp_receipt_mode_help')],
                    ['name' => 'invoices_from', 'type' => 'date', 'label' => 'Only invoices dated on or after', 'config' => 'leasing.okp_invoices_from', 'help' => 'Older invoices are ignored, so a vendor re-sending old invoices cannot trigger an OK to pay for equipment already paid for.'],
                    ['name' => 'review_hours', 'type' => 'number', 'label' => 'Hours to wait before sending', 'config' => 'leasing.okp_review_hours', 'help' => '0 sends on the next pass. Anything higher announces the invoice in Teams first and sends when the wait ends.'],
                    ['name' => 'from_address', 'type' => 'email', 'label' => 'From address', 'config' => 'leasing.okp_from_address', 'help' => 'Who the lessor sees it from. Must be an address the mail relay accepts.'],
                    ['name' => 'from_name', 'type' => 'text', 'label' => 'From name', 'config' => 'leasing.okp_from_name', 'help' => 'The name shown beside the From address.'],
                    ['name' => 'teams_channel', 'type' => 'channel', 'label' => 'Teams channel', 'config' => 'leasing.okp_teams_channel', 'help' => 'Where held invoices are announced.'],
                ],
                'factory' => fn (EmailSampleData $s) => new OkayToPayMail($s->okayToPayInvoice(), sample: true, flow: OkayToPayFlow::lease()),
            ],
            [
                'key' => OkayToPayFlow::PURCHASE,
                'category' => 'store',
                'label' => 'OK to pay (purchases, to accounts payable)',
                'description' => 'Our approval-to-pay for a vendor invoice on a purchase account, sent to our own accounts payable with its purchase order number. Uses the same checks and receipt confirmation as the lessor\'s. One that does not match is held and announced in Teams. It only ever goes to university addresses, and shares no setting with the lessor\'s email.',
                'merge_vars' => ['invoice' => 'The invoice (invoice.invoice_number, invoice.invoice_date)', 'order' => 'The order it bills', 'supplier' => 'The vendor', 'purchase_order' => 'The purchase order number', 'lines' => 'Billed lines (description, quantity, serial, amount)', 'amounts' => 'Formatted totals (amounts.subtotal, amounts.gst, amounts.total)', 'signature' => 'Who it is from'],
                'configurable_recipients' => true,
                'configurable_cc' => true,
                'defaults' => fn () => ['recipients' => config('leasing.purchase_okp_to'), 'cc' => config('leasing.purchase_okp_cc')],
                'internal_only' => true,
                'options' => [
                    ['name' => 'mode', 'type' => 'select', 'label' => 'Sending', 'config' => 'leasing.purchase_okp_mode', 'choices' => [
                        'auto' => 'On — send when the invoice matches',
                        'review' => 'Only when approved in the Invoice Approval Queue',
                        'off' => 'Off — nothing is queued or sent',
                    ], 'help' => 'Whether the OK to pay goes out by itself.'],
                    ['name' => 'acceptance_mode', 'type' => 'select', 'label' => trans('admin/purchase-orders/general.okp_receipt_mode'), 'config' => 'leasing.purchase_okp_acceptance_mode', 'choices' => [
                        'explicit' => trans('admin/purchase-orders/general.okp_receipt_mode_explicit'),
                        'inventory' => trans('admin/purchase-orders/general.okp_receipt_mode_inventory'),
                    ], 'help' => trans('admin/purchase-orders/general.okp_receipt_mode_help')],
                    ['name' => 'invoices_from', 'type' => 'date', 'label' => 'Only invoices dated on or after', 'config' => 'leasing.purchase_okp_invoices_from', 'help' => 'Older invoices are ignored, even if the vendor sends them again. With no date, no invoice is considered.'],
                    ['name' => 'review_hours', 'type' => 'number', 'label' => 'Hours to wait before sending', 'config' => 'leasing.purchase_okp_review_hours', 'help' => '0 sends on the next pass. Anything higher announces the invoice in Teams first and sends when the wait ends.'],
                    ['name' => 'from_address', 'type' => 'email', 'label' => 'From address', 'config' => 'leasing.purchase_okp_from_address', 'help' => 'Who accounts payable sees it from. Must be an address the mail relay accepts.'],
                    ['name' => 'from_name', 'type' => 'text', 'label' => 'From name', 'config' => 'leasing.purchase_okp_from_name', 'help' => 'The name shown beside the From address.'],
                    ['name' => 'teams_channel', 'type' => 'channel', 'label' => 'Teams channel', 'config' => 'leasing.purchase_okp_teams_channel', 'help' => 'Where held invoices are announced.'],
                ],
                'factory' => fn (EmailSampleData $s) => new OkayToPayMail($s->okayToPayPurchaseInvoice(), sample: true, flow: OkayToPayFlow::purchase()),
            ],
            [
                'key' => 'procurement.schedule_initiation',
                'category' => 'store',
                'label' => 'Open next lease schedules (quarterly, to lessor)',
                'description' => 'The quarterly request asking the lessor to open the next pair of lease schedules. Drafted on the 10th of March, June, September and December and sent on the 15th by an automation outside this app, which reads who it goes to from here each time. The wording is edited in the draft itself, so there is no preview.',
                'merge_vars' => [],
                'configurable_recipients' => true,
                'configurable_cc' => true,
                'defaults' => fn () => ['recipients' => config('leasing.schedule_init_to'), 'cc' => config('leasing.schedule_init_cc')],
                'lessor' => fn () => app(LessorGuard::class)->lessorForContract(config('leasing.schedule_init_master')),
                'options' => [
                    ['name' => 'reply_to', 'type' => 'email', 'label' => 'Reply-To', 'config' => 'leasing.schedule_init_reply_to', 'help' => 'Where the lessor\'s reply lands.'],
                    ['name' => 'headsup_to', 'type' => 'email', 'label' => 'Heads-up goes to', 'config' => 'leasing.schedule_init_headsup_to', 'help' => 'Who is told on the 10th that the draft is waiting.'],
                    ['name' => 'spend', 'type' => 'text', 'label' => 'Expected spend per schedule', 'config' => 'leasing.schedule_init_spend', 'help' => 'The figure quoted in the email, as it should read.'],
                ],
            ],

            [
                'key' => 'account.welcome',
                'category' => 'account',
                'label' => 'Welcome (new user)',
                'description' => 'Sent to a new user when their account is created.',
                'merge_vars' => ['first_name' => 'First name', 'last_name' => 'Last name', 'username' => 'Username', 'email' => 'Email', 'token' => 'Invite token', 'expire_date' => 'Invite expiry'],
                'notification' => fn (EmailSampleData $s) => [new WelcomeNotification($s->recipient()), $s->recipient()],
            ],
            [
                'key' => 'account.first_admin',
                'category' => 'account',
                'label' => 'First admin setup',
                'description' => 'Sent to the first administrator during initial setup.',
                'merge_vars' => ['first_name' => 'First name', 'last_name' => 'Last name', 'username' => 'Username', 'email' => 'Email', 'password' => 'Password', 'url' => 'Site URL'],
                'notification' => fn (EmailSampleData $s) => [new FirstAdminNotification($s->firstAdminData()), $s->recipient()],
            ],
            [
                'key' => 'account.expected_checkin_user',
                'category' => 'account',
                'label' => 'Expected checkin reminder (user)',
                'description' => 'Reminds a user that an item assigned to them is due for check-in.',
                'merge_vars' => ['asset' => 'Asset name', 'asset_tag' => 'Asset tag', 'serial' => 'Serial', 'date' => 'Expected checkin (formatted)', 'expected_checkin_date' => 'Expected checkin (raw)'],
                'notification' => fn (EmailSampleData $s) => [new ExpectedCheckinNotification($s->asset()), $s->recipient()],
            ],
            [
                'key' => 'account.inventory',
                'category' => 'account',
                'label' => 'Inventory report (to user)',
                'description' => 'A user’s personal inventory summary, sent on request.',
                'merge_vars' => ['assets' => 'Assigned assets', 'accessories' => 'Assigned accessories', 'licenses' => 'Assigned licenses', 'consumables' => 'Assigned consumables'],
                'notification' => fn (EmailSampleData $s) => [new CurrentInventory($s->userWithInventory()), $s->userWithInventory()],
            ],
        ];
    }

    /**
     * Everything not stated in routing() below: a notification is assumed to
     * be for the person it is about, and therefore stays on email.
     */
    private const DEFAULT_ROUTING = [
        'audience' => 'user',
        'default_delivery' => EmailDelivery::EMAIL,
        'default_channel' => 'Inventory',
    ];

    /**
     * Who each email is really for, and where it is delivered.
     *
     * `audience` is the load-bearing field:
     *
     * - **admin** — internal staff only. Defaults to a Teams card.
     * - **mixed** — one notification with two audiences: the person the item
     *   belongs to gets an email, and internal staff get a copy. Only the
     *   internal copy moves; the user's own mail is never routed to a channel
     *   they cannot read.
     * - **user** / **external** — the recipient is outside the university's
     *   Teams. These stay on email and the Settings → Emails hub does not even
     *   offer the delivery selector for them.
     *
     * `teams` builds the preview card for the hub. An entry without one is not
     * routable, whatever its audience says — see EmailDelivery::isRoutable().
     *
     * @return array<string, array<string, mixed>>
     */
    private static function routing(): array
    {
        $devices = fn (string $audience, callable $teams) => [
            'audience' => $audience,
            'default_delivery' => EmailDelivery::TEAMS,
            'default_channel' => 'Inventory',
            'teams' => $teams,
        ];

        $reports = fn (callable $teams) => [
            'audience' => 'admin',
            'default_delivery' => EmailDelivery::TEAMS,
            'default_channel' => 'Automations',
            'teams' => $teams,
        ];

        $requests = fn (callable $teams) => [
            'audience' => 'admin',
            'default_delivery' => EmailDelivery::TEAMS,
            'default_channel' => 'Inventory',
            'teams' => $teams,
        ];

        $procurement = fn (string $audience, callable $teams) => [
            'audience' => $audience,
            'default_delivery' => EmailDelivery::TEAMS,
            'default_channel' => 'Procurement',
            'teams' => $teams,
        ];

        // Checkouts and check-ins: the item's holder keeps their email, the
        // admin CC becomes a card. The cards themselves come from the
        // notification classes, which already build them for the live event.
        $checkoutish = [];
        foreach ([
            'checkout.asset' => [CheckoutAssetNotification::class, 'checkout'],
            'checkout.accessory' => [CheckoutAccessoryNotification::class, 'accessory'],
            'checkout.component' => [CheckoutComponentNotification::class, 'component'],
            'checkout.consumable' => [CheckoutConsumableNotification::class, 'consumable'],
            'checkout.license' => [CheckoutLicenseSeatNotification::class, 'license'],
            'checkin.asset' => [CheckinAssetNotification::class, 'checkin'],
            'checkin.accessory' => [CheckinAccessoryNotification::class, 'accessory_in'],
            'checkin.component' => [CheckinComponentNotification::class, 'component_in'],
            'checkin.license' => [CheckinLicenseSeatNotification::class, 'license_in'],
        ] as $key => [$class, $shape]) {
            $checkoutish[$key] = $devices('mixed', fn (EmailSampleData $s) => self::sampleCheckoutCard($s, $class, $shape));
        }

        return $checkoutish + [
            'checkout.bulk_asset' => $devices('mixed', fn (EmailSampleData $s) => TeamsCard::make('Assets checked out')
                ->accent('accent')
                ->subtitle($s->recipient()->getAttribute('display_name').' — '.$s->assets()->count().' assets')
                ->table(['Tag', 'Name', 'Model'], $s->assets()->map(fn ($a) => [$a->asset_tag, $a->name, $a->model?->getAttribute('name')])->all())
                ->footer($s->admin()->getAttribute('display_name'))),

            // Acceptance responses go to the admin who started the checkout.
            'acceptance.response' => $devices('admin', fn (EmailSampleData $s) => self::sampleAcceptanceCard($s, 'Item accepted', 'good')),
            'acceptance.accepted_admin' => $devices('admin', fn (EmailSampleData $s) => self::sampleAcceptanceCard($s, 'Item accepted', 'good')),
            'acceptance.declined' => $devices('admin', fn (EmailSampleData $s) => self::sampleAcceptanceCard($s, 'Item declined', 'attention')),

            'agreements.faculty_program_submitted' => $devices('admin', fn (EmailSampleData $s) => TeamsCard::make('Faculty Laptop Program application')
                ->accent('accent')
                ->subtitle($s->recipient()->getAttribute('display_name'))
                ->facts(['Asset' => $s->asset()->asset_tag, 'Choice' => 'Pickup'])
                ->action(trans('general.teams_view_user'), route('users.show', $s->recipient()->id))),

            // The scheduled digests. Every row goes in the card — a report
            // that only says "12 assets" sends the reader looking for the
            // twelve, which is the work the card was meant to save.
            // Columns and accents mirror what the commands actually send, so
            // the preview is the card rather than a description of it.
            'report.expiring_assets' => $reports(fn (EmailSampleData $s) => ReportCard::make(
                trans('mail.Expiring_Assets_Report'), 'warning',
                [trans('admin/hardware/form.tag'), trans('general.name'), trans('admin/hardware/form.model'), trans('mail.assigned_to'), trans('admin/hardware/form.eol_date'), trans('admin/hardware/form.warranty_expires')],
                $s->assets(),
                fn ($a) => [$a->asset_tag, $a->name, $a->model?->getAttribute('name'), $a->assignedTo?->getAttribute('display_name'), $a->eol_date, $a->warranty_expires],
                [trans('admin/settings/general.alert_interval') => 60],
                route('hardware.index'),
            )),
            'report.expiring_licenses' => $reports(fn (EmailSampleData $s) => ReportCard::make(
                trans('mail.Expiring_Licenses_Report'), 'warning',
                [trans('general.name'), trans('general.manufacturer'), trans('admin/licenses/form.expiration'), trans('admin/licenses/form.termination_date')],
                $s->licenses(),
                fn ($l) => [$l->name, $l->manufacturer?->getAttribute('name'), $l->expiration_date, $l->termination_date],
                [trans('admin/settings/general.alert_interval') => 60],
                route('licenses.index'),
            )),
            'report.upcoming_audits' => $reports(fn (EmailSampleData $s) => ReportCard::make(
                trans_choice('mail.upcoming-audits', 3, ['count' => 3, 'threshold' => 30]), 'accent',
                [trans('admin/hardware/form.tag'), trans('general.name'), trans('admin/hardware/form.model'), trans('mail.assigned_to'), trans('general.next_audit_date')],
                $s->assets(),
                fn ($a) => [$a->asset_tag, $a->name, $a->model?->getAttribute('name'), $a->assignedTo?->getAttribute('display_name'), $a->next_audit_date],
                [trans('admin/settings/general.audit_warning_days') => 30],
                route('reports.audit'),
            )),
            'report.contract_renewal' => $reports(fn (EmailSampleData $s) => ReportCard::make(
                trans('mail.contract_renewal_window', ['window' => '30d']), 'warning',
                [trans('general.name'), trans('general.supplier'), trans('admin/contracts/general.contract_number'), trans('admin/contracts/general.end_date')],
                $s->contracts(),
                fn ($c) => [$c->name, $c->supplier?->getAttribute('name'), $c->contract_number, $c->end_date],
                [],
                route('contracts.index'),
            )),
            'report.expected_checkin' => $reports(fn (EmailSampleData $s) => ReportCard::make(
                trans('mail.Expected_Checkin_Report'), 'accent',
                [trans('admin/hardware/form.tag'), trans('general.name'), trans('mail.assigned_to'), trans('admin/hardware/form.expected_checkin')],
                $s->assets(),
                fn ($a) => [$a->asset_tag, $a->name, $a->assignedTo?->getAttribute('display_name'), $a->expected_checkin],
                [],
                route('assets.checkins.due'),
            )),
            'report.low_inventory' => $reports(fn (EmailSampleData $s) => ReportCard::make(
                trans('mail.Low_Inventory_Report'), 'attention',
                [trans('general.name'), trans('general.type'), trans('general.teams_remaining'), trans('mail.min_QTY')],
                $s->lowInventoryItems(),
                fn ($i) => [$i['name'] ?? null, ucfirst((string) ($i['type'] ?? '')), $i['remaining'] ?? null, $i['min_amt'] ?? null],
                [],
                route('reports.index'),
            )),

            'report.procurement_actions' => $procurement('admin', fn (EmailSampleData $s) => ReportCard::make(
                trans('admin/store/general.actions_report_title'), 'attention',
                [trans('admin/store/general.actions_col_action'), trans('admin/store/general.actions_col_reference'), trans('admin/store/general.actions_col_for'), trans('admin/store/general.actions_col_gl'), trans('admin/store/general.actions_col_total'), trans('admin/store/general.actions_col_waiting')],
                [
                    [trans('admin/store/general.actions_review'), $s->storeOrder()->reference(), 'Sample Requester', '6-1234-5678', '$2,398.00', '3 days ago'],
                    [trans('admin/store/general.actions_quote'), $s->storeOrder('ordered', 482)->reference(), 'Sample Requester', null, '$1,899.00', '1 week ago'],
                ],
                fn (array $row) => $row,
                [],
                route('procurement.approvals'),
            )),

            'request.asset' => $requests(fn (EmailSampleData $s) => self::sampleRequestCard($s, 'Asset requested', 'accent')),
            'request.cancel' => $requests(fn (EmailSampleData $s) => self::sampleRequestCard($s, 'Asset request canceled', 'warning')),

            // Store orders: the requester keeps their email; the procurement
            // admin CC becomes a card.
            'store.requested' => $procurement('mixed', fn (EmailSampleData $s) => self::sampleStoreCard($s, 'Store order received', 'accent')),
            'store.approved' => $procurement('mixed', fn (EmailSampleData $s) => self::sampleStoreCard($s, 'Store order approved', 'good')),
            'store.declined' => $procurement('mixed', fn (EmailSampleData $s) => self::sampleStoreCard($s, 'Store order declined', 'attention')),
        ] + array_fill_keys([
            // Addressed to people outside the university: a lessor, a vendor's
            // reps. Recorded as external so it is obvious these are email by
            // nature rather than by an unset default.
            'request.asset_buyout',
            'request.asset_buyout_process',
            'request.lease_pickup',
            'store.vendor_order',
            'procurement.vendor_order',
            'procurement.quote_accepted',
            'procurement.eta_request',
            'procurement.okay_to_pay',
        ], ['audience' => 'external']);
    }

    /**
     * A preview card for one of the checkout/check-in notifications, built by
     * the same toTeamsCard() the live event uses — so what the hub shows is
     * what the channel gets, not a second description of it.
     */
    private static function sampleCheckoutCard(EmailSampleData $s, string $notification, string $shape): TeamsCard
    {
        $card = match ($shape) {
            'checkout' => new $notification($s->asset(), $s->recipient(), $s->admin(), null, 'Loaned for the term.'),
            'checkin' => new $notification($s->asset(), $s->recipient(), $s->admin(), 'Returned in good condition.'),
            'accessory' => new $notification($s->accessory(), $s->recipient(), $s->admin(), null, 'Issued at the help desk.'),
            'accessory_in' => new $notification($s->accessory(), $s->recipient(), $s->admin(), 'Returned to the help desk.'),
            'component' => new $notification($s->component(), $s->asset(), $s->admin(), null, 'Installed during upgrade.'),
            'component_in' => new $notification($s->component(), $s->asset(), $s->admin(), 'Removed during upgrade.'),
            'consumable' => new $notification($s->consumable(), $s->recipient(), $s->admin(), null, 'Picked up from stores.'),
            'license' => new $notification($s->licenseSeat(), $s->recipient(), $s->admin(), null, 'Seat assigned.'),
            'license_in' => new $notification($s->licenseSeat(), $s->recipient(), $s->admin(), 'Seat released.'),
            default => throw new \InvalidArgumentException('No sample card shape "'.$shape.'".'),
        };

        return $card->toTeamsCard();
    }

    private static function sampleAcceptanceCard(EmailSampleData $s, string $title, string $accent): TeamsCard
    {
        $asset = $s->asset();

        return TeamsCard::make($title)
            ->accent($accent)
            ->subtitle($asset->getAttribute('display_name'))
            ->facts([
                trans('mail.assigned_to') => $s->recipient()->getAttribute('display_name'),
                trans('general.asset_tag') => $asset->asset_tag,
                trans('admin/hardware/form.serial') => $asset->serial,
            ])
            ->note('Sample acceptance note.')
            ->action(trans('general.teams_view_asset'), route('hardware.show', $asset->id))
            ->action(trans('general.teams_view_user'), route('users.show', $s->recipient()->id));
    }

    private static function sampleRequestCard(EmailSampleData $s, string $title, string $accent): TeamsCard
    {
        $asset = $s->asset();

        return TeamsCard::make($title)
            ->accent($accent)
            ->subtitle($asset->getAttribute('display_name'))
            ->facts([
                'Requested by' => $s->recipient()->getAttribute('display_name'),
                trans('general.asset_tag') => $asset->asset_tag,
            ])
            ->action(trans('general.teams_view_asset'), route('hardware.show', $asset->id))
            ->action(trans('general.teams_view_user'), route('users.show', $s->recipient()->id));
    }

    private static function sampleStoreCard(EmailSampleData $s, string $title, string $accent): TeamsCard
    {
        $order = $s->storeOrder();

        return TeamsCard::make($title)
            ->accent($accent)
            ->subtitle('Order #'.$order->id)
            ->facts([
                'Requested by' => $order->user?->getAttribute('display_name'),
                'Status' => $order->status,
            ])
            ->action('Open order', route('store.orders'));
    }

    /** @return array<string, array> key => definition */
    public static function flat(): array
    {
        $out = [];
        foreach (self::all() as $entry) {
            $out[$entry['key']] = $entry;
        }

        return $out;
    }

    public static function find(string $key): ?array
    {
        return self::flat()[$key] ?? null;
    }

    /** Build the Mailable for a key from sample data, ready to ->render(). */
    public static function makeMailable(string $key): ?Mailable
    {
        $entry = self::find($key);
        if (! $entry || ! isset($entry['factory'])) {
            return null;
        }

        return ($entry['factory'])(new EmailSampleData);
    }

    /**
     * Build the notification + notifiable pair for a key from sample data.
     * Returns [Notification, Notifiable] or null when the key isn't a
     * notification-channel email.
     *
     * @return array{0: Notification, 1: mixed}|null
     */
    public static function makeNotification(string $key): ?array
    {
        $entry = self::find($key);
        if (! $entry || ! isset($entry['notification'])) {
            return null;
        }

        return ($entry['notification'])(new EmailSampleData);
    }

    /**
     * The Teams card an email would post, built from sample data. Returns null
     * for anything that is not routable to Teams.
     */
    public static function makeTeamsCard(string $key): ?TeamsCard
    {
        $entry = self::find($key);

        if (! $entry || ! isset($entry['teams'])) {
            return null;
        }

        return ($entry['teams'])(new EmailSampleData);
    }

    /**
     * The pristine built-in subject for an email — mailable or notification —
     * used by the hub to show a placeholder. Caller is responsible for setting
     * BaseMailable::$ignoreOverrides so this reads the default, not an override.
     */
    public static function defaultSubject(string $key): string
    {
        $entry = self::find($key);
        if (! $entry) {
            return '';
        }

        try {
            if (isset($entry['factory'])) {
                return (string) ($entry['factory'])(new EmailSampleData)->envelope()->subject;
            }
            if (isset($entry['notification'])) {
                [$notification, $notifiable] = ($entry['notification'])(new EmailSampleData);

                return (string) $notification->toMail($notifiable)->subject;
            }
        } catch (\Throwable $e) {
            return '';
        }

        return '';
    }

    /**
     * Render an email to preview HTML from sample data. Mailables render via
     * ->render(); notification-channel emails render their toMail() MailMessage
     * markdown through the same mail pipeline. Returns null if the key can't be
     * previewed.
     */
    public static function renderPreview(string $key): ?string
    {
        $entry = self::find($key);
        if (! $entry) {
            return null;
        }

        if (isset($entry['factory'])) {
            return ($entry['factory'])(new EmailSampleData)->render();
        }

        if (isset($entry['notification'])) {
            [$notification, $notifiable] = ($entry['notification'])(new EmailSampleData);
            $message = $notification->toMail($notifiable);

            return app(Markdown::class)->render($message->markdown, $message->data());
        }

        return null;
    }

    /** Can this email be previewed (mailable or notification)? */
    public static function isPreviewable(array $entry): bool
    {
        return isset($entry['factory']) || isset($entry['notification']);
    }

    /**
     * Subject/body overrides apply to mailables (via BaseMailable) and to
     * notification-channel emails (via the OverridableMailNotification trait).
     */
    public static function isEditable(array $entry): bool
    {
        return isset($entry['factory']) || isset($entry['notification']);
    }
}
