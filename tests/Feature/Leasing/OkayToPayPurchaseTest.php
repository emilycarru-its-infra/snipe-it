<?php

namespace Tests\Feature\Leasing;

use App\Mail\BaseMailable;
use App\Mail\EmailDelivery;
use App\Mail\EmailRegistry;
use App\Mail\EmailTemplateWriter;
use App\Mail\OkayToPayBatchMail;
use App\Mail\OkayToPayMail;
use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\Company;
use App\Models\EmailTemplate;
use App\Models\OkayToPayDelivery;
use App\Models\OkayToPayFlowRecord;
use App\Models\OkayToPayLegacySettlement;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\PurchaseOrder;
use App\Models\Statuslabel;
use App\Models\Supplier;
use App\Models\SupplierAccount;
use App\Models\User;
use App\Services\InvoiceApproval;
use App\Services\Leasing\LessorGuard;
use App\Services\Leasing\OkayToPay;
use App\Services\Leasing\OkayToPayAcceptance;
use App\Services\Leasing\OkayToPayEdits;
use App\Services\Leasing\OkayToPayFlow;
use App\Services\Leasing\OkayToPayFlowEvidence;
use App\Services\Leasing\OkayToPayHistory;
use App\Services\Leasing\OkayToPayInventoryReceipt;
use App\Services\Settings\Preferences;
use App\Services\SupplierAccounts;
use App\Services\Teams\TeamsNotifier;
use Illuminate\Database\QueryException;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\TestCase;

/**
 * A purchase invoice gets the same checks as a lease invoice, but its OK to
 * pay goes to our own accounts payable: never to a lessor, never outside, and
 * never with the lease email's settings.
 */
class OkayToPayPurchaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config([
            'leasing.okp_mode' => 'auto',
            'leasing.okp_review_hours' => 0,
            'leasing.okp_invoices_from' => '2026-09-01',
            'leasing.okp_to' => 'lessor@lessor.test',
            'leasing.okp_cc' => 'rep@lessor.test',
            'leasing.okp_from_address' => 'lease-approver@example.test',
            'leasing.okp_lessor' => 'Lessor One',
            'leasing.purchase_okp_mode' => 'auto',
            'leasing.purchase_okp_review_hours' => 0,
            'leasing.purchase_okp_invoices_from' => '2026-09-10',
            'leasing.purchase_okp_to' => 'payables@example.test',
            'leasing.purchase_okp_cc' => 'team@example.test',
            'leasing.purchase_okp_from_address' => 'buyer@example.test',
            'leasing.purchase_okp_from_name' => 'The Buyer',
            'leasing.internal_domains' => 'example.test',
            'ecu.teams.post_card_url' => '',
        ]);

        $lessor = Supplier::factory()->create(['name' => 'Lessor One', 'email' => 'lessor@lessor.test']);
        Asset::factory()->create(['lease_contract_id' => '700100-001', 'lessor_id' => $lessor->id]);
    }

    private function order(array $overrides = []): Order
    {
        $supplierId = $overrides['supplier_id'] ?? Supplier::factory()->create()->id;

        return Order::factory()->create(array_merge([
            'order_number' => 'ORD-BUY-1',
            'status' => 'ordered',
            'funding_account' => 'purchase_admin',
            'lease_schedule' => null,
            'quote_total' => 10000.00,
            'quote_confirmed_at' => now(),
            'supplier_id' => $supplierId,
            'purchase_order_id' => PurchaseOrder::factory()->create(['po_number' => 'PO-TEST-1', 'supplier_id' => $supplierId])->id,
        ], $overrides));
    }

    private function ingest(Order $order, string $number = 'INV-BUY-1', string $date = '2026-09-10', ?Asset $asset = null, array $invoice = []): OrderInvoice
    {
        $asset ??= Asset::factory()->create();

        $this->actingAsForApi(User::factory()->superuser()->create())
            ->postJson(route('api.orders.ingest'), [
                'order_number' => $order->order_number,
                'invoice' => array_merge([
                    'invoice_number' => $number,
                    'invoice_date' => $date,
                    'subtotal' => 100,
                    'tax_gst' => 5,
                    'tax_pst' => 0,
                    'shipping' => 0,
                    'total' => 105,
                ], $invoice),
                'items' => [[
                    'asset_id' => $asset->id,
                    'description' => 'Test laptop',
                    'quantity' => 1,
                    'unit_cost' => 100,
                    'warranty_cost' => 0,
                ]],
            ])->assertOk();

        return OrderInvoice::where('invoice_number', $number)->firstOrFail();
    }

    private function accept(OrderInvoice $invoice): OrderInvoice
    {
        $evidence = app(OkayToPayAcceptance::class);
        $evidence->record($invoice, User::factory()->superuser()->create(), [
            'decision' => 'accept',
            'fingerprint' => $evidence->fingerprint($invoice),
            'expected_acceptance_id' => $evidence->latest($invoice)?->id,
            'received_in_full' => true,
            'satisfactory' => true,
            'receipt_reference' => 'Receiving record TEST-RECEIPT',
            'acceptance_reference' => 'Inspection record TEST-CHECK',
        ]);

        return $invoice->refresh();
    }

    private function dispatchDue(): int
    {
        $this->travel(1)->seconds();

        return app(OkayToPay::class)->dispatchDue()['sent'];
    }

    public function test_auto_with_no_wait_sends_to_accounts_payable_only_after_acceptance(): void
    {
        $invoice = $this->ingest($this->order());

        $this->assertSame(OkayToPay::HELD, $invoice->okp_status);
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingSent();

        $this->assertSame(OkayToPay::QUEUED, $this->accept($invoice)->okp_status);
        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame(0, $this->dispatchDue());

        Mail::assertSentCount(1);
        Mail::assertSent(OkayToPayMail::class, function (OkayToPayMail $mail) {
            $this->assertTrue($mail->hasTo('payables@example.test'));
            $this->assertTrue($mail->hasCc('team@example.test'));
            $this->assertFalse($mail->hasTo('lessor@lessor.test'));
            $this->assertFalse($mail->hasCc('rep@lessor.test'));
            $this->assertSame('buyer@example.test', $mail->envelope()->from->address);

            return true;
        });
        $this->assertSame('payables@example.test', $invoice->refresh()->okp_sent_to);
        $this->assertSame('approved', $invoice->approval_status);
    }

    public function test_the_email_and_csv_name_the_purchase_order_and_no_lease(): void
    {
        $mail = new OkayToPayMail($this->ingest($this->order()));
        $payload = $mail->freeze();

        foreach (['subject', 'html', 'csv'] as $part) {
            $this->assertStringContainsString('PO-TEST-1', $payload[$part]);
            $this->assertStringNotContainsStringIgnoringCase('schedule', $payload[$part]);
            $this->assertStringNotContainsStringIgnoringCase('lessor', $payload[$part]);
        }
        $this->assertStringStartsWith('Invoice,"Invoice Date",Vendor,"Purchase Order",Order,', $payload['csv']);
    }

    public function test_an_invoice_charged_to_its_own_purchase_order_names_that_one(): void
    {
        $invoice = $this->ingest($this->order());
        $invoice->update(['purchase_order_id' => PurchaseOrder::factory()->create(['po_number' => 'PO-TEST-2'])->id]);

        $subject = (new OkayToPayMail($invoice->fresh()))->envelope()->subject;
        $this->assertStringContainsString('PO-TEST-2', $subject);
        $this->assertStringNotContainsString('PO-TEST-1', $subject);
    }

    public function test_the_lease_email_and_csv_are_unchanged(): void
    {
        $order = $this->order(['funding_account' => 'lease_admin', 'lease_schedule' => '700100-009']);
        $invoice = $this->accept($this->ingest($order));

        $this->assertArrayNotHasKey('purchase_order', app(OkayToPayAcceptance::class)->snapshot($invoice));
        $this->assertSame(1, $this->dispatchDue());
        Mail::assertSent(OkayToPayMail::class, function (OkayToPayMail $mail) {
            $this->assertTrue($mail->hasTo('lessor@lessor.test'));
            $this->assertFalse($mail->hasTo('payables@example.test'));
            $this->assertFalse($mail->hasCc('team@example.test'));
            $this->assertStringStartsWith('Invoice,"Invoice Date",Vendor,"Equipment Schedule",Order,', $mail->csv());
            $this->assertStringContainsString('Equipment Schedule 700100-009', $mail->render());
            $this->assertStringNotContainsString('PO-TEST-1', $mail->envelope()->subject);

            return true;
        });
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function ordersThatAreNotPurchases(): array
    {
        return [
            'blank account' => [['funding_account' => null]],
            'unknown account' => [['funding_account' => 'made_up']],
            'lease account with no schedule' => [['funding_account' => 'lease_admin']],
            'purchase account on a schedule' => [['lease_schedule' => '700100-009']],
        ];
    }

    #[DataProvider('ordersThatAreNotPurchases')]
    public function test_an_order_that_is_not_clearly_a_purchase_is_left_alone(array $overrides): void
    {
        $order = $this->order($overrides);
        $invoice = $this->ingest($order);

        $this->assertFalse(OkayToPayFlow::isPurchase($order));
        $this->assertFalse(app(OkayToPay::class)->applies($invoice));
        $this->assertNull($invoice->okp_status);
    }

    public function test_an_account_set_up_for_the_lessors_flow_is_never_a_purchase(): void
    {
        config(['leasing.okp_funding_accounts' => ['lease_admin', 'purchase_admin']]);

        $this->assertFalse(OkayToPayFlow::isPurchase($this->order()));
    }

    public function test_adjustments_never_qualify(): void
    {
        $invoice = $this->ingest($this->order());

        foreach (OrderInvoice::ADJUSTMENT_TYPES as $type) {
            $invoice->invoice_type = $type;
            $this->assertFalse(app(OkayToPay::class)->applies($invoice), $type);
        }
    }

    public function test_review_waits_in_the_queue_and_sends_only_once_approved(): void
    {
        config(['leasing.purchase_okp_mode' => 'review']);
        $invoice = $this->accept($this->ingest($this->order()));
        $this->assertSame(OkayToPay::QUEUED, $invoice->refresh()->okp_status);

        $this->travel(2)->days();
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingOutgoing();

        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        app(InvoiceApproval::class)->apply($invoice->refresh(), $actor, ['approval_status' => 'approved']);

        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame(OkayToPay::SENT, $invoice->refresh()->okp_status);
    }

    public static function unknownModes(): array
    {
        return ['capitalised' => ['Review'], 'padded' => [' auto'], 'on' => ['on'], 'yes' => ['yes']];
    }

    #[DataProvider('unknownModes')]
    public function test_an_unknown_purchase_mode_holds_instead_of_sending(string $mode): void
    {
        config(['leasing.purchase_okp_mode' => $mode]);
        $this->assertSame('invalid', OkayToPayFlow::purchase()->mode());

        $invoice = $this->ingest($this->order());
        try {
            $this->accept($invoice);
            $this->fail('An acceptance was recorded under an unknown mode.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('mode setting is not valid', $e->getMessage());
        }
        $this->travel(2)->days();

        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
        Mail::assertNothingOutgoing();
    }

    public function test_the_code_default_is_off(): void
    {
        $defaults = require config_path('leasing.php');

        $this->assertSame('off', $defaults['purchase_okp_mode']);
        $this->assertSame('', $defaults['purchase_okp_invoices_from']);
        $this->assertSame('', $defaults['purchase_okp_to']);
        $this->assertFalse($defaults['purchase_okp_group_by_order']);
    }

    /** @return array<string, array{string, string}> */
    public static function settingsThatMeanNothingIsEligible(): array
    {
        return [
            'off' => ['leasing.purchase_okp_mode', 'off'],
            'no cutoff' => ['leasing.purchase_okp_invoices_from', ''],
        ];
    }

    #[DataProvider('settingsThatMeanNothingIsEligible')]
    public function test_without_a_required_setting_ordinary_approval_still_works(string $name, string $value): void
    {
        config([$name => $value]);
        $invoice = $this->ingest($this->order());

        $this->assertNull($invoice->okp_status);
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);

        $this->assertSame('approved', $invoice->refresh()->approval_status);
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingSent();
    }

    public function test_each_flow_has_its_own_switch(): void
    {
        config(['leasing.okp_mode' => 'off']);
        $purchase = $this->accept($this->ingest($this->order()));
        $lease = $this->ingest($this->order([
            'order_number' => 'ORD-LEASE-1', 'funding_account' => 'lease_admin', 'lease_schedule' => '700100-009',
        ]), 'INV-LEASE-1');

        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame(OkayToPay::SENT, $purchase->refresh()->okp_status);
        $this->assertNull($lease->okp_status);

        $later = $this->accept($this->ingest($purchase->order, 'INV-BUY-2'));
        config(['leasing.okp_mode' => 'auto', 'leasing.purchase_okp_mode' => 'off']);
        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::QUEUED, $later->refresh()->okp_status);
    }

    public function test_the_cutoff_day_is_in_and_the_day_before_stays_out_when_sent_again(): void
    {
        $order = $this->order();
        $asset = Asset::factory()->create();

        $this->assertNull($this->ingest($order, 'INV-BEFORE', '2026-09-09', $asset)->okp_status);
        $this->assertNull($this->ingest($order, 'INV-BEFORE', '2026-09-09', $asset)->okp_status);
        $this->assertSame(OkayToPay::HELD, $this->ingest($order, 'INV-ON', '2026-09-10')->okp_status);
    }

    public function test_an_invoice_that_arrived_before_switch_on_waits_for_a_trigger(): void
    {
        config(['leasing.purchase_okp_mode' => 'off']);
        $order = $this->order();
        $asset = Asset::factory()->create();
        $this->ingest($order, 'INV-EARLY', '2026-09-10', $asset);

        config(['leasing.purchase_okp_mode' => 'auto']);
        $this->dispatchDue();
        $this->assertNull(OrderInvoice::where('invoice_number', 'INV-EARLY')->first()->okp_status);

        $this->assertSame(OkayToPay::HELD, $this->ingest($order, 'INV-EARLY', '2026-09-10', $asset)->okp_status);
    }

    public function test_an_invoice_approved_before_switch_on_is_never_authorized(): void
    {
        config(['leasing.purchase_okp_mode' => 'off']);
        $order = $this->order();
        $asset = Asset::factory()->create();
        $invoice = $this->ingest($order, 'INV-OLD', '2026-09-10', $asset);
        $invoice->update(['approval_status' => 'approved']);

        config(['leasing.purchase_okp_mode' => 'auto']);
        $this->assertNull($this->ingest($order, 'INV-OLD', '2026-09-10', $asset)->okp_status);

        $invoice->refresh()->update(['approval_status' => 'pending']);
        $this->ingest($order, 'INV-OLD', '2026-09-10', $asset);
        $this->expectException(ValidationException::class);
        $this->accept($invoice->refresh());
    }

    public function test_inventory_receipt_follows_the_purchase_setting_not_the_lease_one(): void
    {
        config(['leasing.okp_acceptance_mode' => 'explicit', 'leasing.purchase_okp_acceptance_mode' => 'inventory']);
        $ordered = Statuslabel::factory()->pending()->create(['name' => 'New (Ordered)']);
        $received = Statuslabel::factory()->pending()->create(['name' => 'New (Inventoried)']);
        $bought = Asset::factory()->create(['status_id' => $ordered->id]);
        $leased = Asset::factory()->create(['status_id' => $ordered->id]);
        $purchase = $this->ingest($this->order(), asset: $bought);
        $lease = $this->ingest($this->order([
            'order_number' => 'ORD-LEASE-1', 'funding_account' => 'lease_admin', 'lease_schedule' => '700100-009',
        ]), 'INV-LEASE-1', asset: $leased);

        $this->actingAs(User::factory()->superuser()->create(), 'web');
        $bought->update(['status_id' => $received->id]);
        $leased->update(['status_id' => $received->id]);
        app(OkayToPay::class)->consider($purchase->refresh());
        app(OkayToPay::class)->consider($lease->refresh());

        $this->assertSame(OkayToPay::QUEUED, $purchase->refresh()->okp_status);
        $this->assertSame(OkayToPay::HELD, $lease->refresh()->okp_status);
        $this->assertSame(1, $this->dispatchDue());
    }

    public function test_grouping_shares_one_email_per_purchase_order(): void
    {
        config(['leasing.purchase_okp_group_by_order' => true, 'leasing.okp_group_by_order' => false]);
        $order = $this->order();
        $first = $this->ingest($order, 'INV-A');
        $second = $this->ingest($order, 'INV-B');
        $third = $this->ingest($order, 'INV-C');
        $third->update(['purchase_order_id' => PurchaseOrder::factory()->create(['po_number' => 'PO-TEST-2', 'supplier_id' => $order->supplier_id])->id]);
        foreach ([$first, $second, $third] as $invoice) {
            $this->accept($invoice->refresh());
        }

        $this->assertSame(3, $this->dispatchDue());
        Mail::assertSentCount(2);
        Mail::assertSent(OkayToPayBatchMail::class, function (OkayToPayBatchMail $mail) {
            $this->assertTrue($mail->hasTo('payables@example.test'));
            $this->assertStringContainsString('PO PO-TEST-1', $mail->envelope()->subject);
            $html = $mail->render();
            $this->assertStringContainsString('Invoice INV-A on purchase order PO-TEST-1', $html);
            $this->assertStringContainsString('Invoice INV-B on purchase order PO-TEST-1', $html);
            $this->assertStringContainsString('$210.00', $html);
            $this->assertStringNotContainsString('INV-C', $html);
            $this->assertStringNotContainsStringIgnoringCase('schedule', $html);
            $rows = array_map(fn ($row) => str_getcsv($row, escape: ''), explode("\n", trim($mail->csv())));
            $this->assertSame(['Purchase Order', 'PO-TEST-1', 'PO-TEST-1'], array_column($rows, 3));

            return true;
        });
        Mail::assertSent(OkayToPayMail::class, fn (OkayToPayMail $mail) => get_class($mail) === OkayToPayMail::class
            && str_contains($mail->envelope()->subject, 'PO-TEST-2') && str_contains($mail->render(), 'INV-C'));
        $this->assertSame(3, OkayToPayDelivery::where('status', OkayToPay::SENT)->count());

        $this->expectException(\InvalidArgumentException::class);
        new OkayToPayBatchMail(collect([$first->fresh(), $third->fresh()]));
    }

    public function test_the_vendor_order_number_never_stands_in_for_a_purchase_order(): void
    {
        $invoice = $this->ingest($this->order(['purchase_order_id' => null, 'vendor_order_number' => 'VENDOR-1']));

        $this->assertSame(OkayToPay::HELD, $invoice->okp_status);
        $this->assertStringContainsString('needs a purchase order number', implode(' ', $invoice->okp_reasons));
    }

    public function test_a_repost_without_a_purchase_order_keeps_a_purchase_invoices_own(): void
    {
        $own = PurchaseOrder::factory()->create(['po_number' => 'PO-TEST-2'])->id;
        $asset = Asset::factory()->create();

        foreach ([[self::AS_PURCHASE, $own], [self::AS_LEASE, null]] as $i => [$funding, $expected]) {
            $order = $this->order($funding + ['order_number' => 'ORD-REPOST-'.$i]);
            $this->ingest($order, 'INV-REPOST-'.$i, asset: $asset)->update(['purchase_order_id' => $own]);
            $this->assertEquals($expected, $this->ingest($order, 'INV-REPOST-'.$i, asset: $asset)->purchase_order_id);
        }
    }

    public function test_with_nobody_to_tell_the_invoice_is_held_and_says_so(): void
    {
        config(['leasing.purchase_okp_to' => '']);
        $invoice = $this->ingest($this->order());

        $this->assertSame([], OkayToPayFlow::purchase()->recipients());
        $this->assertSame(OkayToPay::HELD, $invoice->okp_status);
        $this->assertStringContainsString('no recipient is configured', implode(' ', $invoice->okp_reasons));

        config(['leasing.purchase_okp_cc' => '']);
        $this->assertSame([], OkayToPayFlow::purchase()->cc());
    }

    public function test_an_email_declared_with_no_lessor_is_internal_only_when_saved(): void
    {
        $this->assertSame(['rep@lessor.test'], EmailTemplateWriter::foreignForLessor(
            ['lessor' => fn () => null],
            'sample.key',
            ['recipients' => 'ok@example.test', 'cc' => 'rep@lessor.test'],
            new EmailTemplate(['key' => 'sample.key']),
        ));
    }

    public function test_lease_grouping_does_not_group_purchases(): void
    {
        config(['leasing.purchase_okp_group_by_order' => false, 'leasing.okp_group_by_order' => true]);
        $order = $this->order();
        $first = $this->ingest($order, 'INV-A');
        $second = $this->ingest($order, 'INV-B');
        $this->accept($first);
        $this->accept($second->refresh());

        $this->assertSame(2, $this->dispatchDue());
        Mail::assertSentCount(2);
        Mail::assertNotSent(OkayToPayBatchMail::class);
    }

    public function test_settings_refuse_every_outside_address_including_a_lessors(): void
    {
        $this->actingAs(User::factory()->superuser()->create());

        foreach (['recipients', 'cc'] as $field) {
            foreach (['lessor@lessor.test', 'someone@outside.test', 'someone@sub.example.test'] as $address) {
                $this->post(route('settings.emails.save'), ['key' => OkayToPayFlow::PURCHASE, $field => [$address]])
                    ->assertSessionHasErrors('cc');
            }
        }
        $this->assertNull(EmailTemplate::forKey(OkayToPayFlow::PURCHASE));

        $this->post(route('settings.emails.save'), [
            'key' => OkayToPayFlow::PURCHASE, 'recipients' => ['other@example.test'], 'options' => ['mode' => 'review'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['other@example.test'], OkayToPayFlow::purchase()->recipients());
        $this->assertSame('review', OkayToPayFlow::purchase()->mode());
        $this->assertSame(['lessor@lessor.test'], OkayToPayFlow::lease()->recipients());
        $this->assertSame('auto', OkayToPayFlow::lease()->mode());
    }

    public function test_the_settings_api_refuses_outside_addresses_too(): void
    {
        $this->actingAsForApi(User::factory()->superuser()->create())
            ->patchJson(route('api.settings.emails.update', OkayToPayFlow::PURCHASE), ['cc' => ['lessor@lessor.test']])
            ->assertJsonPath('status', 'error');
        $this->assertNull(EmailTemplate::forKey(OkayToPayFlow::PURCHASE));

        $this->patchJson(route('api.settings.emails.update', OkayToPayFlow::PURCHASE), ['cc' => ['other@example.test']])
            ->assertJsonPath('status', 'success');
        $this->assertSame(['other@example.test'], OkayToPayFlow::purchase()->cc());
    }

    public function test_only_a_plain_internal_address_counts_as_internal(): void
    {
        $this->assertSame(
            ['a@outside.test;b@example.test', 'example.test', 'a@example.test.outside.test'],
            app(LessorGuard::class)->externalRecipients([
                'ok@example.test', 'OK@EXAMPLE.TEST', 'a@outside.test;b@example.test', 'example.test', 'a@example.test.outside.test',
            ]),
        );
    }

    /** @return array<string, array{string}> */
    public static function recipientSettings(): array
    {
        return ['to' => ['leasing.purchase_okp_to'], 'cc' => ['leasing.purchase_okp_cc']];
    }

    #[DataProvider('recipientSettings')]
    public function test_an_outside_default_address_holds_the_send(string $setting): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        config([$setting => 'lessor@lessor.test']);

        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
        $this->assertStringContainsString('lessor@lessor.test', implode(' ', $invoice->okp_reasons));
        $this->assertSame(0, OkayToPayDelivery::count());
        Mail::assertNothingSent();
    }

    public function test_an_address_that_stops_being_internal_after_the_claim_blocks_the_handoff(): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        OkayToPayDelivery::created(fn () => config(['leasing.internal_domains' => 'elsewhere.test']));

        try {
            $this->assertSame(0, $this->dispatchDue());
            Mail::assertNothingSent();
            $delivery = OkayToPayDelivery::where('invoice_id', $invoice->id)->firstOrFail();
            $this->assertSame('blocked', $delivery->status);
            $this->assertStringContainsString('payables@example.test', $delivery->error);
        } finally {
            OkayToPayDelivery::flushEventListeners();
        }
    }

    public function test_the_sample_is_marked_and_only_goes_to_its_sender(): void
    {
        $actor = User::factory()->superuser()->create(['email' => 'reviewer@example.test']);
        EmailTemplate::create(['key' => OkayToPayFlow::PURCHASE, 'subject' => 'Custom', 'body' => 'Custom body']);
        BaseMailable::flushSubjectCache();

        $sample = EmailRegistry::makeMailable(OkayToPayFlow::PURCHASE);
        $this->assertStringContainsString('NOT PAYMENT AUTHORIZATION', $sample->envelope()->subject);
        $this->assertStringContainsString('NOT PAYMENT AUTHORIZATION', $sample->render());
        $this->assertStringContainsString('Purchase Order', $sample->csv());
        $this->assertFalse(EmailDelivery::isRoutable(EmailRegistry::find(OkayToPayFlow::PURCHASE)));

        $this->actingAsForApi($actor)
            ->postJson(route('api.settings.emails.test', OkayToPayFlow::PURCHASE), ['to' => 'payables@example.test'])
            ->assertStatus(409);
        Mail::assertNothingSent();
    }

    private const AS_PURCHASE = ['funding_account' => 'purchase_admin', 'lease_schedule' => null];

    private const AS_LEASE = ['funding_account' => 'lease_admin', 'lease_schedule' => '700100-009'];

    /** @return array<string, array{array<string, ?string>, array<string, ?string>, string}> */
    public static function reclassifications(): array
    {
        $cases = [];
        foreach (['purchase to lease' => [self::AS_PURCHASE, self::AS_LEASE], 'lease to purchase' => [self::AS_LEASE, self::AS_PURCHASE]] as $name => [$from, $to]) {
            foreach (['queued', 'claimed', 'sent', 'approved'] as $stage) {
                $cases["$name, $stage"] = [$from, $to, $stage];
            }
        }

        return $cases;
    }

    /**
     * @param  array<string, ?string>  $from
     * @param  array<string, ?string>  $to
     */
    #[DataProvider('reclassifications')]
    public function test_a_reclassified_invoice_never_reaches_the_other_payer(array $from, array $to, string $stage): void
    {
        $order = $this->order($from);
        $asset = Asset::factory()->create();
        $invoice = $this->accept($this->ingest($order, asset: $asset));

        if ($stage === 'claimed') {
            $this->failTransport();
            $this->assertSame(0, $this->dispatchDue());
            $this->assertSame(OkayToPay::UNCERTAIN, $invoice->refresh()->okp_status);
            Mail::fake();
        } elseif ($stage === 'sent') {
            $this->assertSame(1, $this->dispatchDue());
            Mail::fake();
        } elseif ($stage === 'approved') {
            $actor = User::factory()->superuser()->create();
            $this->actingAs($actor);
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        }

        $flows = OkayToPayFlowRecord::pluck('flow')->all();
        $order->refresh()->update($to);
        $this->ingest($order, asset: $asset);
        try {
            $this->accept($invoice->refresh());
            $this->fail('A reclassified invoice must not gain fresh acceptance');
        } catch (ValidationException) {
            $this->assertSame($flows, OkayToPayFlowRecord::pluck('flow')->all());
        }
        $this->assertSame(0, $this->dispatchDue());
        $this->assertFalse(app(OkayToPay::class)->send($invoice->refresh()));
        Mail::assertNothingSent();
    }

    /**
     * @param  array<string, ?string>  $from
     * @param  array<string, ?string>  $to
     */
    #[DataProvider('reclassifications')]
    public function test_the_same_vendor_invoice_number_never_reaches_the_other_payer(array $from, array $to, string $stage): void
    {
        $order = $this->order($from);
        $invoice = $this->accept($this->ingest($order));
        if ($stage === 'claimed') {
            $this->failTransport();
            $this->dispatchDue();
        } elseif ($stage === 'sent') {
            $this->assertSame(1, $this->dispatchDue());
        } elseif ($stage === 'approved') {
            $invoice->update(['approval_status' => 'approved']);
        }
        Mail::fake();
        $invoice->refresh()->delete();

        $other = $this->order($to + ['order_number' => 'ORD-OTHER', 'supplier_id' => $order->supplier_id]);
        $again = $this->ingest($other);
        $this->assertNotSame($invoice->id, $again->id);
        try {
            $this->accept($again);
            $this->fail('A repeated invoice number must not gain acceptance for the other payer');
        } catch (ValidationException) {
        }
        $this->assertSame(0, $this->dispatchDue());
        $again->refresh()->update(['approval_status' => 'approved']);
        $this->assertFalse(app(OkayToPay::class)->send($again));
        Mail::assertNothingSent();
    }

    /**
     * @param  array<string, ?string>  $from
     * @param  array<string, ?string>  $to
     */
    #[DataProvider('ordinaryApprovals')]
    public function test_an_ordinary_approval_blocks_both_flows_after_reclassification(array $from, array $to): void
    {
        config(['leasing.okp_invoices_from' => '', 'leasing.purchase_okp_invoices_from' => '']);
        $order = $this->order($from);
        $asset = Asset::factory()->create();
        $invoice = $this->ingest($order, asset: $asset);
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        $invoice = app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'pending']);

        config(['leasing.okp_invoices_from' => '2026-09-01', 'leasing.purchase_okp_invoices_from' => '2026-09-01']);
        $order->refresh()->update($to);
        $this->ingest($order, asset: $asset);
        $this->assertSame(0, $this->dispatchDue());
        $this->expectException(ValidationException::class);
        $this->accept($invoice->refresh());
    }

    /** @return array<string, array{array<string, ?string>, array<string, ?string>}> */
    public static function ordinaryApprovals(): array
    {
        return [
            'purchase to lease' => [self::AS_PURCHASE, self::AS_LEASE],
            'lease to purchase' => [self::AS_LEASE, self::AS_PURCHASE],
            'purchase stays' => [self::AS_PURCHASE, self::AS_PURCHASE],
        ];
    }

    public function test_manual_approval_of_an_eligible_purchase_cannot_bypass_the_checks(): void
    {
        $invoice = $this->ingest($this->order());
        $invoice->forceFill(['okp_status' => null])->save();
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        try {
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
            $this->fail('An eligible purchase cannot be approved without acceptance');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval_status', $e->errors());
        }
        $this->assertNotSame('approved', $invoice->refresh()->approval_status);
    }

    public function test_an_invoice_in_neither_flow_is_still_approved_the_ordinary_way(): void
    {
        $invoice = $this->ingest($this->order(['funding_account' => 'made_up']));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        $this->assertSame('approved', $invoice->refresh()->approval_status);
        $this->assertSame(0, OkayToPayFlowRecord::count());
    }

    /** @return array<string, array{array<string, ?string>, array<string, ?string>, string}> */
    public static function repeatedNumbers(): array
    {
        $cases = [];
        foreach (['lease to purchase' => [self::AS_LEASE, self::AS_PURCHASE], 'purchase to lease' => [self::AS_PURCHASE, self::AS_LEASE]] as $name => [$from, $to]) {
            foreach (['on', 'off', 'before the cutoff', 'settled'] as $state) {
                $cases["$name, $state"] = [$from, $to, $state];
            }
        }

        return $cases;
    }

    /**
     * A row never handled itself, whose vendor and number the other flow has.
     *
     * @param  array<string, ?string>  $from
     * @param  array<string, ?string>  $to
     */
    private function repeatedNumber(array $from, array $to): OrderInvoice
    {
        $order = $this->order($from);
        $handled = $this->ingest($order);
        $this->assertNotNull($handled->okp_status);

        return OrderInvoice::factory()->create([
            'order_id' => $this->order($to + ['order_number' => 'ORD-OTHER', 'supplier_id' => $order->supplier_id])->id,
            'invoice_number' => ' inv-buy-1 ',
            'invoice_date' => '2026-09-10',
            'approval_status' => 'pending',
            'okp_status' => null,
        ]);
    }

    private function assertApprovalRefused(OrderInvoice $invoice): void
    {
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        try {
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
            $this->fail('An invoice the other flow has handled must not be approved');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('was already handled', implode(' ', $e->errors()['approval_status']));
        }

        $invoice->refresh();
        $this->assertSame('pending', $invoice->approval_status);
        $this->assertNull($invoice->approved_at);
        $this->assertNull($invoice->approved_by);
    }

    /**
     * @param  array<string, ?string>  $from
     * @param  array<string, ?string>  $to
     */
    #[DataProvider('repeatedNumbers')]
    public function test_a_number_the_other_flow_handled_cannot_be_approved_by_hand(array $from, array $to, string $state): void
    {
        $invoice = $this->repeatedNumber($from, $to);

        match ($state) {
            'on' => null,
            'off' => config(['leasing.purchase_okp_mode' => 'off']),
            'before the cutoff' => config([
                'leasing.okp_invoices_from' => '2026-09-11',
                'leasing.purchase_okp_invoices_from' => '2026-09-11',
            ]),
            'settled' => $invoice->forceFill(['ap_status' => 'paid'])->save(),
        };

        $this->assertApprovalRefused($invoice);
    }

    public function test_clearing_the_funding_of_a_handled_purchase_does_not_free_its_approval(): void
    {
        $order = $this->order();
        $invoice = $this->ingest($order);
        $order->refresh()->update(['funding_account' => null]);
        $this->assertApprovalRefused($invoice->refresh());

        $invoice->forceFill(['okp_status' => null])->save();
        $this->assertApprovalRefused($invoice->refresh());
    }

    public function test_the_queue_and_the_api_refuse_a_number_the_other_flow_handled(): void
    {
        $invoice = $this->repeatedNumber(self::AS_LEASE, self::AS_PURCHASE);
        $actor = User::factory()->superuser()->create();

        $this->actingAs($actor, 'web')
            ->patch(route('reports.procurement.invoice-approval.update', $invoice->id), ['approval_status' => 'approved'])
            ->assertSessionHasErrors('approval_status');
        $this->assertSame('pending', $invoice->refresh()->approval_status);

        $this->actingAsForApi($actor)
            ->patchJson(route('api.order-invoices.approval', $invoice->id), ['approval_status' => 'approved'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
        $this->assertSame('pending', $invoice->refresh()->approval_status);
    }

    public function test_an_approval_already_given_can_still_be_resaved_disputed_and_reopened(): void
    {
        $invoice = $this->repeatedNumber(self::AS_LEASE, self::AS_PURCHASE);
        $actor = User::factory()->superuser()->create();
        $invoice->forceFill(['approval_status' => 'approved', 'approved_at' => '2026-09-15 10:00:00', 'approved_by' => $actor->id])->save();
        $other = User::factory()->superuser()->create();
        $this->actingAs($other);
        $approval = app(InvoiceApproval::class);

        $invoice = $approval->apply($invoice, $other, ['approval_status' => 'approved', 'notes' => 'Filed']);
        $this->assertSame('Filed', $invoice->refresh()->notes);
        $this->assertSame('2026-09-15 10:00:00', $invoice->approved_at->toDateTimeString());
        $this->assertEquals($actor->id, $invoice->approved_by);

        $this->assertSame('disputed', $approval->apply($invoice, $other, ['approval_status' => 'disputed'])->approval_status);
        $this->assertSame('pending', $approval->apply($invoice, $other, ['approval_status' => 'pending'])->approval_status);
        $this->assertApprovalRefused($invoice->refresh());
    }

    public function test_approval_with_no_flow_record_is_unchanged(): void
    {
        config(['leasing.purchase_okp_mode' => 'off', 'leasing.okp_invoices_from' => '']);
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        foreach ([self::AS_PURCHASE, self::AS_LEASE, ['funding_account' => null]] as $i => $funding) {
            $invoice = $this->ingest($this->order($funding + ['order_number' => 'ORD-PLAIN-'.$i]), 'INV-PLAIN-'.$i);
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
            $this->assertSame('approved', $invoice->refresh()->approval_status);
        }
        $this->assertSame(0, OkayToPayFlowRecord::count());
    }

    private function retire(string ...$keys): void
    {
        SupplierAccount::query()->when($keys, fn ($query) => $query->whereIn('key', $keys))->update(['active' => false]);
        SupplierAccounts::flush();
    }

    private function blur(Order $order, string $change): void
    {
        match ($change) {
            'funding cleared' => $order->update(['funding_account' => null]),
            'funding unrecognised' => $order->update(['funding_account' => 'made_up']),
            'funding by alias' => $order->update(['funding_account' => 'purchase']),
            'schedule added' => $order->update(['lease_schedule' => '700100-009']),
            'account retired' => $this->retire('purchase_admin'),
            'every account retired' => $this->retire(),
            'paid by a lessor' => SupplierAccount::where('key', 'purchase_admin')->update(['payee' => 'csi']),
            'off the purchase list' => config(['leasing.purchase_okp_funding_accounts' => []]),
            'on the lease list' => config(['leasing.okp_funding_accounts' => ['lease_admin', 'purchase_admin']]),
        };
        SupplierAccounts::flush();
    }

    /** @return array<string, array{string}> */
    public static function unclearOrders(): array
    {
        return [
            'funding cleared' => ['funding cleared'],
            'funding unrecognised' => ['funding unrecognised'],
            'funding by alias' => ['funding by alias'],
            'schedule added' => ['schedule added'],
            'account retired' => ['account retired'],
            'every account retired' => ['every account retired'],
            'paid by a lessor' => ['paid by a lessor'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function listEdits(): array
    {
        return [
            'off the purchase list' => ['off the purchase list'],
            'on the lease list' => ['on the lease list'],
        ];
    }

    #[DataProvider('unclearOrders')]
    #[DataProvider('listEdits')]
    public function test_a_purchase_repeating_a_lease_number_stays_refused_however_its_order_changes(string $change): void
    {
        $invoice = $this->repeatedNumber(self::AS_LEASE, self::AS_PURCHASE);
        $this->blur($invoice->order, $change);

        $this->assertApprovalRefused($invoice->fresh());
    }

    #[DataProvider('unclearOrders')]
    public function test_a_number_the_purchase_flow_handled_is_refused_once_its_order_is_unclear(string $change): void
    {
        $invoice = $this->repeatedNumber(self::AS_PURCHASE, self::AS_PURCHASE);
        $this->blur($invoice->order, $change);

        $this->assertApprovalRefused($invoice->fresh());
    }

    /** The lists choose what gets an OK to pay. They say nothing about who pays. */
    #[DataProvider('listEdits')]
    public function test_editing_a_list_does_not_change_who_pays(string $change): void
    {
        $order = $this->order();
        $this->blur($order, $change);
        $this->assertSame(OkayToPayFlow::PURCHASE, OkayToPayFlow::payerOf($order));

        $this->blur($order, 'schedule added');
        $this->assertNull(OkayToPayFlow::payerOf($order));
    }

    public function test_a_lease_needs_a_lease_account_and_a_schedule_with_a_known_lessor(): void
    {
        $order = $this->order(self::AS_LEASE);
        $this->assertSame(OkayToPayFlow::LEASE, OkayToPayFlow::payerOf($order));

        foreach ([
            ['lease_schedule' => null],
            ['lease_schedule' => '999999-001'],
            ['funding_account' => 'lease'],
            ['funding_account' => 'LEASE_ADMIN'],
            ['funding_account' => null],
        ] as $facts) {
            $this->assertNull(OkayToPayFlow::payerOf((clone $order)->forceFill($facts)), json_encode($facts));
        }
        $this->assertNull(OkayToPayFlow::payerOf(null));

        SupplierAccount::where('key', 'lease_admin')->update(['payee' => 'ecu']);
        $this->assertNull(OkayToPayFlow::payerOf($order));
    }

    public function test_records_from_both_flows_always_refuse(): void
    {
        foreach ([[self::AS_PURCHASE, OkayToPayFlow::LEASE], [self::AS_LEASE, OkayToPayFlow::PURCHASE]] as $i => [$funding, $other]) {
            $invoice = $this->ingest($this->order($funding + ['order_number' => 'ORD-BOTH-'.$i]), 'INV-BOTH-'.$i);
            OkayToPayFlowRecord::create(['invoice_id' => $invoice->id, 'invoice_key' => '', 'flow' => $other, 'created_at' => now()]);

            $invoice->forceFill(['okp_status' => null])->save();
            $this->assertApprovalRefused($invoice->fresh());
        }
    }

    public function test_a_clear_lease_with_its_own_record_is_approved_as_before(): void
    {
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $this->assertSame([OkayToPayFlow::LEASE], OkayToPayFlowRecord::pluck('flow')->all());
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        $this->assertSame('approved', $invoice->refresh()->approval_status);
        $this->assertSame(1, $this->dispatchDue());
    }

    public function test_an_unclear_lease_needs_reconciling_to_approve_but_its_own_sending_is_unchanged(): void
    {
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $this->retire('lease_admin');

        $this->assertApprovalRefused($invoice);
        $this->assertSame(1, $this->dispatchDue());
        Mail::assertSent(OkayToPayMail::class, fn (OkayToPayMail $mail) => $mail->hasTo('lessor@lessor.test'));
    }

    public function test_a_queued_purchase_is_not_sent_once_its_payer_is_unclear(): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        // With no account active, SupplierAccounts answers from its seed list.
        $this->retire();
        $this->assertTrue(OkayToPayFlow::isPurchase($invoice->order));

        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
        $this->assertStringContainsString('was already handled', implode(' ', $invoice->okp_reasons));
        Mail::assertNothingSent();
    }

    #[DataProvider('unclearOrders')]
    public function test_an_unclear_order_with_no_flow_record_is_approved_as_before(string $change): void
    {
        config(['leasing.purchase_okp_mode' => 'off']);
        $invoice = $this->ingest($this->order());
        $this->blur($invoice->order, $change);
        $this->assertSame(0, OkayToPayFlowRecord::count());
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        $this->assertSame('approved', $invoice->refresh()->approval_status);
    }

    public function test_an_approval_already_given_can_be_resaved_when_its_order_is_unclear(): void
    {
        $invoice = $this->repeatedNumber(self::AS_LEASE, self::AS_PURCHASE);
        $actor = User::factory()->superuser()->create();
        $invoice->forceFill(['approval_status' => 'approved', 'approved_at' => '2026-09-15 10:00:00', 'approved_by' => $actor->id])->save();
        // Not by editing the order, which would take the approval back.
        $this->blur($invoice->order, 'account retired');
        $this->actingAs($actor);
        $approval = app(InvoiceApproval::class);

        $approval->apply($invoice, $actor, ['approval_status' => 'approved', 'notes' => 'Filed']);
        $this->assertSame('Filed', $invoice->refresh()->notes);
        $this->assertSame('2026-09-15 10:00:00', $invoice->approved_at->toDateTimeString());
        $this->assertSame('disputed', $approval->apply($invoice, $actor, ['approval_status' => 'disputed'])->approval_status);
        $this->assertSame('pending', $approval->apply($invoice, $actor, ['approval_status' => 'pending'])->approval_status);
        $this->assertApprovalRefused($invoice->refresh());
    }

    private const AS_OTHER_LEASE = ['funding_account' => 'lease_admin', 'lease_schedule' => '800200-003'];

    private function otherLessor(): Supplier
    {
        $lessor = Supplier::firstOrCreate(['name' => 'Lessor Two'], ['email' => 'rep@second.test']);
        Asset::factory()->create(['lease_contract_id' => '800200-001', 'lessor_id' => $lessor->id]);

        return $lessor;
    }

    public function test_a_number_handled_for_one_lessor_cannot_be_approved_for_another(): void
    {
        $this->otherLessor();
        $invoice = $this->repeatedNumber(self::AS_LEASE, self::AS_OTHER_LEASE);
        $this->assertFalse(app(OkayToPay::class)->applies($invoice));
        $actor = User::factory()->superuser()->create();

        $this->actingAs($actor, 'web')
            ->patch(route('reports.procurement.invoice-approval.update', $invoice->id), ['approval_status' => 'approved'])
            ->assertSessionHasErrors('approval_status');
        $this->assertSame('pending', $invoice->refresh()->approval_status);

        $this->assertApprovalRefused($invoice);

        $this->actingAsForApi($actor)
            ->patchJson(route('api.order-invoices.approval', $invoice->id), ['approval_status' => 'approved'])
            ->assertStatus(422);
        $this->assertSame('pending', $invoice->refresh()->approval_status);
    }

    public function test_an_account_off_the_purchase_list_is_not_a_purchase(): void
    {
        config(['leasing.purchase_okp_funding_accounts' => ['purchase_curriculum']]);

        $this->assertFalse(OkayToPayFlow::isPurchase($this->order()));
    }

    public function test_a_lease_account_on_the_purchase_list_is_still_a_lease(): void
    {
        config(['leasing.purchase_okp_funding_accounts' => ['lease_admin'], 'leasing.okp_funding_accounts' => []]);

        $this->assertFalse(OkayToPayFlow::isPurchase($this->order(['funding_account' => 'lease_admin'])));
    }

    public function test_an_invoice_with_no_order_gets_the_lease_rules(): void
    {
        $this->assertFalse(OkayToPayFlow::for(null)->forPurchases());
        $this->assertFalse(OkayToPayFlow::for(new OrderInvoice)->forPurchases());
    }

    public function test_a_device_with_a_lessor_or_lease_contract_holds_a_purchase(): void
    {
        $order = $this->order();
        $lessor = Supplier::where('name', 'Lessor One')->firstOrFail();
        foreach ([['lessor_id' => $lessor->id], ['lease_contract_id' => '700100-009']] as $i => $facts) {
            $invoice = $this->ingest($order, 'INV-LEASED-'.$i, asset: Asset::factory()->create($facts));
            $this->assertSame(OkayToPay::HELD, $invoice->okp_status);
            $this->assertStringContainsString('cannot be paid for as a purchase', implode(' ', $invoice->okp_reasons));
        }
    }

    public function test_inventory_receipt_never_accepts_a_line_with_no_device(): void
    {
        config(['leasing.purchase_okp_acceptance_mode' => 'inventory']);
        $ordered = Statuslabel::factory()->pending()->create(['name' => 'New (Ordered)']);
        $received = Statuslabel::factory()->pending()->create(['name' => 'New (Inventoried)']);
        $asset = Asset::factory()->create(['status_id' => $ordered->id]);
        $invoice = $this->ingest($this->order(), asset: $asset, invoice: ['subtotal' => 110, 'tax_gst' => 5.5, 'total' => 115.5]);
        $line = $invoice->items()->first()->replicate();
        $line->forceFill(['item_type' => null, 'item_id' => null, 'description' => 'Cable', 'unit_cost' => 10])->save();

        $this->actingAs(User::factory()->superuser()->create(), 'web');
        $asset->update(['status_id' => $received->id]);
        app(OkayToPay::class)->consider($invoice->refresh());

        $this->assertSame([], app(OkayToPay::class)->mismatches($invoice, requireAcceptance: false));
        $this->assertNull(app(OkayToPayAcceptance::class)->latest($invoice));
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
    }

    /** A received device and a nine-cable line, billed on one invoice. */
    private function invoiceWithCables(): array
    {
        config(['leasing.purchase_okp_acceptance_mode' => 'inventory']);
        $ordered = Statuslabel::factory()->pending()->create(['name' => 'New (Ordered)']);
        $received = Statuslabel::factory()->pending()->create(['name' => 'New (Inventoried)']);
        $asset = Asset::factory()->create(['status_id' => $ordered->id]);
        $order = $this->order();
        $invoice = $this->ingest($order, asset: $asset, invoice: ['subtotal' => 190, 'tax_gst' => 9.5, 'total' => 199.5]);
        $line = $invoice->items()->first()->replicate();
        $line->forceFill(['item_type' => null, 'item_id' => null, 'description' => 'Cable', 'quantity' => 9, 'unit_cost' => 10])->save();

        $this->actingAs(User::factory()->superuser()->create(), 'web');
        $asset->update(['status_id' => $received->id]);

        return [$order, $invoice->refresh(), $line->refresh()];
    }

    public function test_an_accessory_line_counts_once_a_person_confirms_every_billed_unit(): void
    {
        [$order, $invoice, $line] = $this->invoiceWithCables();
        $this->assertNotNull($line->received_at);
        app(OkayToPay::class)->consider($invoice);
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);

        $this->post(route('orders.items.receive', ['order' => $order->id, 'item' => $line->id]))->assertRedirect();
        app(OkayToPay::class)->consider($invoice->refresh());

        $acceptance = app(OkayToPayAcceptance::class)->latest($invoice);
        $this->assertSame('accept', $acceptance?->decision);
        $this->assertStringStartsWith('inventory-receipt-v1:', (string) $acceptance->acceptance_reference);
        $this->assertSame(OkayToPay::QUEUED, $invoice->refresh()->okp_status);
    }

    public function test_receiving_a_confirmed_line_again_moves_no_stock_and_keeps_the_receipt_date(): void
    {
        [$order, , $line] = $this->invoiceWithCables();
        $before = $line->received_at->format('Y-m-d H:i:s');

        $this->travel(1)->hours();
        $this->post(route('orders.items.receive', ['order' => $order->id, 'item' => $line->id]))->assertRedirect();

        $this->assertSame($before, $line->refresh()->received_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, Actionlog::where('item_type', Order::class)->where('item_id', $order->id)
            ->where('log_meta', 'like', '%inventory-line-receipt-v1%')->count());
    }

    public function test_a_line_changed_after_its_confirmation_needs_confirming_again(): void
    {
        [$order, $invoice, $line] = $this->invoiceWithCables();
        $this->post(route('orders.items.receive', ['order' => $order->id, 'item' => $line->id]))->assertRedirect();
        $line->refresh()->forceFill(['description' => 'Cable, 2 m'])->save();
        app(OkayToPay::class)->consider($invoice->refresh());

        $this->assertTrue(app(OkayToPayInventoryReceipt::class)->lineNeedsConfirmation($line->refresh()));
        $this->assertSame(0, $this->dispatchDue());
        $this->assertNull(OkayToPayDelivery::where('invoice_id', $invoice->id)->first());
    }

    public function test_receiving_a_line_again_by_itself_leaves_an_earlier_confirmation_behind(): void
    {
        [$order, $invoice, $line] = $this->invoiceWithCables();
        $this->post(route('orders.items.receive', ['order' => $order->id, 'item' => $line->id]))->assertRedirect();
        $this->post(route('orders.items.unreceive', ['order' => $order->id, 'item' => $line->id]))->assertRedirect();

        Auth::forgetGuards();
        $this->travel(1)->minutes();
        $line->refresh()->markReceived();
        app(OkayToPay::class)->consider($invoice->refresh());

        $this->assertTrue(app(OkayToPayInventoryReceipt::class)->lineNeedsConfirmation($line->refresh()));
        $this->assertSame(0, $this->dispatchDue());
        $this->assertNull(OkayToPayDelivery::where('invoice_id', $invoice->id)->first());
    }

    public function test_a_service_key_cannot_confirm_an_accessory_line(): void
    {
        [$order, $invoice, $line] = $this->invoiceWithCables();
        Auth::forgetGuards();

        $this->actingAsForApi(User::factory()->superuser()->create())
            ->postJson(route('api.orders.receive', $order->id), ['items' => [$line->id]])->assertOk();
        app(OkayToPay::class)->consider($invoice->refresh());

        $this->assertNull(app(OkayToPayAcceptance::class)->latest($invoice));
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
    }

    public function test_an_acceptance_recorded_before_purchases_existed_stays_valid(): void
    {
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $evidence = app(OkayToPayAcceptance::class);

        // The exact top-level facts, in order, that fingerprints were made from.
        $this->assertSame(['policy', 'invoice', 'order', 'lines'], array_keys($evidence->snapshot($invoice)));

        DB::table('okay_to_pay_flows')->delete();
        $this->assertSame([], $evidence->reasons($invoice));
        $this->assertSame(1, $this->dispatchDue());
    }

    public function test_the_same_lessor_keeps_its_record_and_still_sends_automatically(): void
    {
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $lessor = Supplier::where('name', 'Lessor One')->firstOrFail();
        $this->assertSame([$lessor->id], OkayToPayFlowRecord::pluck('lessor_id')->all());

        // Another schedule with the same lessor is the same payer.
        $invoice->order->update(['lease_schedule' => '700100-010']);
        $this->accept($invoice->refresh());
        $this->assertNull(OkayToPayFlow::approvalConflict($invoice));
        $this->assertSame(1, $this->dispatchDue());

        $delivery = OkayToPayDelivery::firstOrFail();
        $this->assertSame([OkayToPayFlow::LEASE, $lessor->id], [$delivery->flow, $delivery->lessor_id]);
        $this->assertSame([$lessor->id], OkayToPayFlowRecord::pluck('lessor_id')->all());
    }

    private function moveToOtherLessor(Order $order, string $how): void
    {
        $other = Supplier::where('name', 'Lessor Two')->firstOrFail();
        match ($how) {
            'schedule' => DB::table('orders')->where('id', $order->id)->update(['lease_schedule' => '800200-003']),
            'assets' => DB::table('assets')->where('lease_contract_id', '700100-001')->update(['lessor_id' => $other->id]),
            'prefix' => DB::table('assets')->where('lease_contract_id', '700100-001')->update(['lessor_id' => null])
                + DB::table('suppliers')->where('id', $other->id)->update(['contract_prefixes' => '700100']),
        };
        app(LessorGuard::class)->forgetPrefixes();
        config([
            'leasing.okp_lessor' => 'Lessor Two',
            'leasing.okp_to' => 'rep@second.test',
            'leasing.okp_cc' => 'team@example.test',
        ]);
    }

    /** @return array<string, array{string}> */
    public static function lessorChanges(): array
    {
        return ['schedule' => ['schedule'], 'assets' => ['assets'], 'prefix' => ['prefix']];
    }

    #[DataProvider('lessorChanges')]
    public function test_a_recorded_lease_never_moves_to_another_lessor(string $how): void
    {
        $this->otherLessor();
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $before = OkayToPayFlowRecord::pluck('lessor_id')->all();
        $this->moveToOtherLessor($invoice->order, $how);
        $invoice = $invoice->fresh();
        $this->assertTrue(app(OkayToPay::class)->applies($invoice));

        try {
            $this->accept($invoice);
            $this->fail('Acceptance must not move an invoice to another lessor');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('was already handled', implode(' ', $e->errors()['decision']));
        }
        $this->assertSame(0, $this->dispatchDue());
        $this->assertApprovalRefused($invoice->fresh());
        $this->assertSame($before, OkayToPayFlowRecord::pluck('lessor_id')->all());
        Mail::assertNothingSent();
    }

    #[DataProvider('lessorChanges')]
    public function test_a_claim_for_one_lessor_is_never_handed_to_another(string $how): void
    {
        $this->otherLessor();
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        OkayToPayDelivery::created(fn () => $this->moveToOtherLessor($invoice->order, $how));

        try {
            $this->assertSame(0, $this->dispatchDue());
            Mail::assertNothingSent();
            $delivery = OkayToPayDelivery::firstOrFail();
            $this->assertSame('blocked', $delivery->status);
            $this->assertStringContainsString('was already handled', $delivery->error);
        } finally {
            OkayToPayDelivery::flushEventListeners();
        }
    }

    public function test_changing_only_the_configured_lessor_never_sends(): void
    {
        $this->otherLessor();
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        config(['leasing.okp_lessor' => 'Lessor Two', 'leasing.okp_to' => 'rep@second.test', 'leasing.okp_cc' => '']);

        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
        Mail::assertNothingSent();
    }

    public function test_an_unknown_or_disagreeing_lessor_is_never_a_match(): void
    {
        $lessor = Supplier::where('name', 'Lessor One')->firstOrFail();
        foreach ([[0], [$lessor->id, 0], [$lessor->id, $this->otherLessor()->id]] as $i => $ids) {
            $invoice = OrderInvoice::factory()->create([
                'order_id' => $this->order(self::AS_LEASE + ['order_number' => 'ORD-IDS-'.$i])->id,
                'invoice_number' => 'INV-IDS-'.$i, 'invoice_date' => '2026-09-10',
                'approval_status' => 'pending', 'okp_status' => null,
            ]);
            foreach ($ids as $id) {
                OkayToPayFlow::add($invoice->id, null, OkayToPayFlow::LEASE, $id);
            }
            $this->assertSame(count($ids), OkayToPayFlow::records($invoice)->count());
            $this->assertTrue(OkayToPayFlow::lease()->conflictsWith($invoice));
            $this->assertApprovalRefused($invoice);
        }
    }

    /** Leave things as a build that recorded no payer would have. */
    private function asOldBuild(): void
    {
        DB::table('okay_to_pay_flows')->delete();
        DB::table('okay_to_pay_deliveries')->update(['flow' => null, 'lessor_id' => null]);
    }

    /** @return array<string, array{bool, bool}> */
    public static function upgrades(): array
    {
        return [
            'queued, backfilled' => [true, true],
            'queued during the deploy' => [true, false],
            'held, backfilled' => [false, true],
            'held during the deploy' => [false, false],
        ];
    }

    #[DataProvider('upgrades')]
    public function test_an_unsent_lease_still_sends_after_the_upgrade(bool $queued, bool $backfilled): void
    {
        $invoice = $this->ingest($this->order(self::AS_LEASE));
        if ($queued) {
            $this->accept($invoice);
        }
        $this->asOldBuild();
        if ($backfilled) {
            app(OkayToPayFlowEvidence::class)->backfill();
        }
        if (! $queued) {
            $this->accept($invoice->refresh());
        }

        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame(OkayToPay::SENT, $invoice->refresh()->okp_status);
        $this->assertSame([Supplier::where('name', 'Lessor One')->value('id')], OkayToPayFlowRecord::pluck('lessor_id')->all());
    }

    public function test_a_lessor_that_could_not_be_told_is_filled_in_once_while_unsent(): void
    {
        $invoice = $this->ingest($this->order(['lease_schedule' => '900300-001'] + self::AS_LEASE));
        $this->assertSame([0], OkayToPayFlowRecord::pluck('lessor_id')->all());

        $lessor = Supplier::where('name', 'Lessor One')->firstOrFail();
        Asset::factory()->create(['lease_contract_id' => '900300-001', 'lessor_id' => $lessor->id]);
        app(OkayToPay::class)->consider($invoice->refresh());
        $this->assertSame([$lessor->id], OkayToPayFlowRecord::pluck('lessor_id')->all());

        $this->accept($invoice->refresh());
        $this->assertSame(1, $this->dispatchDue());
    }

    /** @return array<string, array{string, bool}> */
    public static function oldRows(): array
    {
        return [
            'queued' => ['queued', true],
            'held' => ['held', true],
            'sent with no claim' => ['sent', false],
            'uncertain with no claim' => ['uncertain', false],
            'sent date only' => ['sent date', false],
            'approved, not sent' => ['approved', false],
            'approved, then reopened' => ['reopened', false],
            'settled' => ['settled', false],
            'number already claimed' => ['claimed elsewhere', false],
            'schedule with no known lessor' => ['no lessor', false],
        ];
    }

    #[DataProvider('oldRows')]
    public function test_the_backfill_names_a_lessor_only_for_rows_proven_unsent(string $case, bool $known): void
    {
        $this->otherLessor();
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        if ($case === 'reopened') {
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'pending']);
        }
        match ($case) {
            'queued', 'reopened' => null,
            'held' => $this->setRow($invoice, ['okp_status' => 'held']),
            'sent', 'uncertain' => $this->setRow($invoice, ['okp_status' => $case]),
            'sent date' => $this->setRow($invoice, ['okp_sent_at' => now()]),
            'approved' => $this->setRow($invoice, ['approval_status' => 'approved']),
            'settled' => $this->settle($invoice),
            'claimed elsewhere' => $this->claim(999999, OkayToPayHistory::identityKey($invoice->order->supplier_id, 'INV-BUY-1')),
            'no lessor' => DB::table('orders')->where('id', $invoice->order_id)->update(['lease_schedule' => '999999-001']),
        };
        $this->asOldBuild();

        $evidence = app(OkayToPayFlowEvidence::class);
        $evidence->backfill();
        $expected = $known ? Supplier::where('name', 'Lessor One')->value('id') : 0;
        $records = fn () => OkayToPayFlowRecord::where('invoice_id', $invoice->id)->pluck('lessor_id')->all();
        $this->assertSame([$expected], $records());

        $evidence->backfill();
        $this->assertSame([$expected], $records());

        if ($known) {
            // Once known, running it again on another lessor's schedule changes nothing.
            DB::table('orders')->where('id', $invoice->order_id)->update(['lease_schedule' => '800200-003']);
            $evidence->backfill();
            $evidence->reconcile($invoice->fresh());
            $this->assertSame([$expected], $records());
        } else {
            $evidence->reconcile($invoice->fresh());
            $this->assertSame([0], $records());
            $this->assertNotNull(OkayToPayFlow::approvalConflict($invoice->fresh()));
        }
    }

    /** @param  array<string, mixed>  $values */
    private function setRow(OrderInvoice $invoice, array $values): void
    {
        DB::table('order_invoices')->where('id', $invoice->id)->update($values);
    }

    private function settle(OrderInvoice $invoice, string $reason = 'previously_sent'): void
    {
        OkayToPayLegacySettlement::create([
            'invoice_id' => $invoice->id,
            'supplier_id' => $invoice->order->supplier_id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_key' => OkayToPayHistory::identityKey($invoice->order->supplier_id, $invoice->invoice_number),
            'reason' => $reason,
            'snapshot' => [],
            'created_at' => now(),
        ]);
    }

    private function claim(int $invoiceId, string $key): void
    {
        OkayToPayDelivery::create([
            'invoice_id' => $invoiceId, 'invoice_key' => $key, 'acceptance_id' => 999999, 'fingerprint' => str_repeat('0', 64),
            'status' => 'sent', 'recipients' => 'lessor@lessor.test', 'cc' => '', 'payload' => '{}',
            'payload_digest' => '', 'routing_digest' => '', 'claimed_at' => now(),
        ]);
    }

    /** @return array<string, array{string, bool}> */
    public static function oldClaims(): array
    {
        return [
            'frozen schedule, after the order moved' => ['order moved', true],
            'frozen schedule, after the row was deleted' => ['row deleted', true],
            'no acceptance' => ['no acceptance', false],
            'another acceptance' => ['wrong acceptance', false],
            'a billed device was another lessor\'s' => ['other device', false],
            'told someone else' => ['other recipient', false],
            'told only us' => ['internal recipient', false],
            'frozen schedule has no known lessor' => ['unknown schedule', false],
        ];
    }

    #[DataProvider('oldClaims')]
    public function test_the_backfill_judges_a_claim_once_and_only_on_what_was_frozen(string $case, bool $known): void
    {
        $other = $this->otherLessor();
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $this->assertSame(1, $this->dispatchDue());
        $acceptance = app(OkayToPayAcceptance::class)->latest($invoice);
        $snapshot = $acceptance->snapshot;
        $freeze = fn (array $facts) => DB::table('okay_to_pay_acceptances')->where('id', $acceptance->id)->update(['snapshot' => json_encode($facts)]);
        $claims = DB::table('okay_to_pay_deliveries');

        switch ($case) {
            case 'order moved':
                DB::table('orders')->where('id', $invoice->order_id)->update(['lease_schedule' => '800200-003']);
                config(['leasing.okp_lessor' => 'Lessor Two']);
                break;
            case 'row deleted':
                $invoice->refresh()->delete();
                break;
            case 'no acceptance':
                $claims->update(['acceptance_id' => 999999]);
                break;
            case 'wrong acceptance':
                $claims->update(['fingerprint' => str_repeat('0', 64)]);
                break;
            case 'other device':
                $snapshot['lines'][0][13] = $other->id;
                $freeze($snapshot);
                break;
            case 'other recipient':
                $claims->update(['cc' => 'rep@second.test']);
                break;
            case 'internal recipient':
                $claims->update(['recipients' => 'team@example.test', 'cc' => '']);
                break;
            case 'unknown schedule':
                $snapshot['order'][6] = '999999-001';
                $freeze($snapshot);
                break;
        }
        $this->asOldBuild();
        app(OkayToPayFlowEvidence::class)->backfill();

        $expected = $known ? Supplier::where('name', 'Lessor One')->value('id') : 0;
        $check = function () use ($expected, $invoice) {
            $this->assertSame([$expected], OkayToPayFlowRecord::where('invoice_id', $invoice->id)->pluck('lessor_id')->unique()->values()->all());
            $this->assertSame($expected, OkayToPayDelivery::firstOrFail()->lessor_id);
        };
        $check();

        // A prefix or address that changes later cannot change what was decided.
        DB::table('suppliers')->where('name', 'Lessor One')->update(['email' => 'new@elsewhere.test']);
        DB::table('okay_to_pay_acceptances')->where('id', $acceptance->id)->update(['snapshot' => json_encode($acceptance->snapshot)]);
        app(OkayToPayFlowEvidence::class)->backfill();
        $check();
    }

    public function test_the_migration_can_carry_on_after_stopping_part_way(): void
    {
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $this->asOldBuild();

        (require database_path('migrations/2026_11_28_130000_create_okay_to_pay_flows.php'))->up();
        $this->assertSame([$invoice->id], OkayToPayFlowRecord::pluck('invoice_id')->all());
    }

    public function test_a_claim_made_by_the_old_build_during_the_deploy_still_blocks(): void
    {
        $order = $this->order(self::AS_LEASE);
        $this->accept($this->ingest($order));
        $this->assertSame(1, $this->dispatchDue());
        $this->asOldBuild();
        DB::table('order_invoices')->delete();
        DB::table('okay_to_pay_legacy_settlements')->delete();

        $invoice = OrderInvoice::factory()->create([
            'order_id' => $this->order(self::AS_PURCHASE + ['order_number' => 'ORD-OTHER', 'supplier_id' => $order->supplier_id])->id,
            'invoice_number' => 'INV-BUY-1', 'approval_status' => 'pending', 'okp_status' => null,
        ]);
        $this->assertApprovalRefused($invoice);
    }

    public function test_a_past_send_known_only_from_its_settlement_still_blocks(): void
    {
        config(['leasing.purchase_okp_mode' => 'off']);
        $invoice = OrderInvoice::factory()->create([
            'order_id' => $this->order()->id, 'invoice_number' => 'INV-BUY-1', 'approval_status' => 'pending', 'okp_status' => null,
        ]);
        $gone = clone $invoice;
        $gone->id = 999999;
        $this->settle($gone);
        $this->assertApprovalRefused($invoice);

        // An ordinary approval told nobody, so it is no record of a payer.
        $plain = OrderInvoice::factory()->create([
            'order_id' => $invoice->order_id, 'invoice_number' => 'INV-PLAIN', 'approval_status' => 'pending', 'okp_status' => null,
        ]);
        $this->settle($plain, 'legacy_approved');
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        app(InvoiceApproval::class)->apply($plain, $actor, ['approval_status' => 'approved']);
        $this->assertSame('approved', $plain->refresh()->approval_status);
    }

    /** @return array<string, array{string, bool}> */
    public static function identityEdits(): array
    {
        $cases = [];
        foreach (['renumbered', 'new vendor', 'renumbered twice'] as $edit) {
            $cases[$edit] = [$edit, false];
            $cases["$edit, then deleted"] = [$edit, true];
        }

        return $cases;
    }

    #[DataProvider('identityEdits')]
    public function test_a_record_follows_an_invoice_to_its_new_vendor_or_number(string $edit, bool $deleted): void
    {
        $order = $this->order(self::AS_LEASE);
        $handled = $this->ingest($order);
        $supplierId = $order->supplier_id;
        $number = 'INV-NEW';

        if ($edit === 'new vendor') {
            $number = 'INV-BUY-1';
            $supplierId = Supplier::factory()->create()->id;
            $order->refresh()->update(['supplier_id' => $supplierId]);
        } else {
            $handled->update(['invoice_number' => 'INV-NEW']);
            if ($edit === 'renumbered twice') {
                $handled->update(['invoice_number' => 'INV-NEWEST']);
            }
        }
        if ($deleted) {
            $handled->refresh()->delete();
        }

        $invoice = OrderInvoice::factory()->create([
            'order_id' => $this->order(self::AS_PURCHASE + ['order_number' => 'ORD-OTHER', 'supplier_id' => $supplierId])->id,
            'invoice_number' => $number, 'approval_status' => 'pending', 'okp_status' => null,
        ]);
        $this->assertApprovalRefused($invoice);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unsettledApEvidence(): array
    {
        return [
            'unknown status' => [['ap_status' => 'Paid?']],
            'unknown status with a voucher' => [['ap_status' => 'Paid?', 'ap_voucher_number' => 'V-1']],
            'zero amount' => [['ap_paid_amount' => 0]],
            'negative amount' => [['ap_paid_amount' => -1]],
            'entered with a zero amount' => [['ap_status' => 'entered', 'ap_paid_amount' => 0]],
            'on hold with a negative amount' => [['ap_status' => 'on_hold', 'ap_paid_amount' => -1]],
            'voucher with a zero amount' => [['ap_voucher_number' => 'V-1', 'ap_paid_amount' => 0]],
            'voucher with a method' => [['ap_voucher_number' => 'V-1', 'ap_payment_method' => 'EFT']],
            'voucher with a reference' => [['ap_voucher_number' => 'V-1', 'ap_payment_reference' => 'R-1']],
            'payment method' => [['ap_payment_method' => 'EFT']],
            'payment reference' => [['ap_payment_reference' => 'R-1']],
            'entered with a method' => [['ap_status' => 'entered', 'ap_payment_method' => 'EFT']],
            'entered with a reference' => [['ap_status' => 'entered', 'ap_payment_reference' => 'R-1']],
            'on hold with a method' => [['ap_status' => 'on_hold', 'ap_payment_method' => 'EFT']],
            'on hold with a reference' => [['ap_status' => 'on_hold', 'ap_payment_reference' => 'R-1']],
        ];
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function settledApEvidence(): array
    {
        return [
            'scheduled' => [['ap_status' => 'scheduled']],
            'paid' => [['ap_status' => 'paid']],
            'partially paid' => [['ap_status' => 'partially_paid']],
            'voided' => [['ap_status' => 'voided']],
            'paid date' => [['ap_paid_at' => '2026-09-12']],
            'paid amount' => [['ap_paid_amount' => 1]],
            'voided with a paid date' => [['ap_status' => 'voided', 'ap_paid_at' => '2026-09-12']],
            'on hold with a paid date' => [['ap_status' => 'on_hold', 'ap_paid_at' => '2026-09-12']],
            'entered with an amount' => [['ap_status' => 'entered', 'ap_paid_amount' => 1]],
            'voucher with a paid date' => [['ap_voucher_number' => 'V-1', 'ap_paid_at' => '2026-09-12']],
        ];
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function ordinaryApProcessing(): array
    {
        return [
            'entered' => [['ap_status' => 'entered']],
            'on hold' => [['ap_status' => 'on_hold']],
            'voucher' => [['ap_voucher_number' => 'V-1']],
            'entered with a voucher' => [['ap_status' => 'entered', 'ap_voucher_number' => 'V-1']],
            'on hold with a voucher' => [['ap_status' => 'on_hold', 'ap_voucher_number' => 'V-1']],
        ];
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('ordinaryApProcessing')]
    public function test_ordinary_ap_processing_does_not_stop_an_automatic_send(array $facts): void
    {
        // As if entered first, so it is there for every check along the way.
        $invoice = $this->unconsidered($facts);
        app(OkayToPay::class)->consider($invoice);
        $this->assertSame(OkayToPay::QUEUED, $this->accept($invoice->refresh())->okp_status);

        $this->assertSame(1, $this->dispatchDue());
        Mail::assertSentCount(1);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function ordinaryApApprovals(): array
    {
        $cases = [];
        foreach (self::ordinaryApProcessing() as $name => [$facts]) {
            $cases["$name, queue"] = [$facts, 'queue'];
            $cases["$name, API"] = [$facts, 'API'];
        }

        return $cases;
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('ordinaryApApprovals')]
    public function test_ordinary_ap_processing_neither_stops_nor_replaces_an_approval(array $facts, string $how): void
    {
        config(['leasing.purchase_okp_mode' => 'review']);
        $invoice = $this->ingest($this->order());
        $this->setRow($invoice, $facts);
        // It is no substitute for acceptance.
        $this->assertRefusedByQueueAndApi($invoice->refresh(), null, 'acceptance evidence is missing');

        $invoice = $this->accept($invoice->refresh());
        $actor = User::factory()->superuser()->create();
        if ($how === 'queue') {
            $this->actingAs($actor, 'web')
                ->patch(route('reports.procurement.invoice-approval.update', $invoice->id), ['approval_status' => 'approved'])
                ->assertSessionHasNoErrors();
        } else {
            $this->actingAsForApi($actor)
                ->patchJson(route('api.order-invoices.approval', $invoice->id), ['approval_status' => 'approved'])
                ->assertOk()->assertJsonPath('status', 'success');
        }
        $this->assertSame('approved', $invoice->refresh()->approval_status);
        $this->assertSame(1, $this->dispatchDue());
    }

    /** @return array<string, array{array<string, mixed>, ?string}> */
    public static function apChangesAfterAClaim(): array
    {
        return [
            'voucher' => [['ap_voucher_number' => 'V-1'], null],
            'entered' => [['ap_status' => 'entered'], null],
            'on hold' => [['ap_status' => 'on_hold'], null],
            'paid date' => [['ap_paid_at' => '2026-09-12'], 'nothing to approve here'],
            'paid amount, with a voucher' => [['ap_voucher_number' => 'V-1', 'ap_paid_amount' => 105], 'nothing to approve here'],
            'scheduled' => [['ap_status' => 'scheduled'], 'nothing to approve here'],
            'payment method' => [['ap_payment_method' => 'EFT'], 'Accounts payable already has'],
        ];
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('apChangesAfterAClaim')]
    public function test_ap_is_checked_again_between_claim_and_handoff(array $facts, ?string $reason): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        OkayToPayDelivery::created(fn () => $this->setRow($invoice, $facts));

        try {
            $this->assertSame($reason === null ? 1 : 0, $this->dispatchDue());
            $delivery = OkayToPayDelivery::firstOrFail();
            $this->assertSame($reason === null ? OkayToPay::SENT : 'blocked', $delivery->status);
            if ($reason === null) {
                Mail::assertSentCount(1);
            } else {
                Mail::assertNothingSent();
                $this->assertStringContainsString($reason, $delivery->error);
            }
        } finally {
            OkayToPayDelivery::flushEventListeners();
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function apEvidenceThatStops(): array
    {
        return [
            ...array_combine(array_map(fn ($name) => "unsettled: $name", array_keys(self::unsettledApEvidence())), self::unsettledApEvidence()),
            ...array_combine(array_map(fn ($name) => "settled: $name", array_keys(self::settledApEvidence())), self::settledApEvidence()),
        ];
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('apEvidenceThatStops')]
    public function test_other_ap_evidence_still_stops_the_queue_and_the_api(array $facts): void
    {
        config(['leasing.purchase_okp_mode' => 'review']);
        $invoice = $this->accept($this->ingest($this->order()));
        $this->setRow($invoice, $facts);

        $this->assertRefusedByQueueAndApi($invoice->refresh(), null, 'Accounts payable already has');
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('unsettledApEvidence')]
    public function test_unsettled_ap_evidence_holds_and_cannot_be_approved(array $facts): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        $this->setRow($invoice, $facts);
        $invoice->refresh();
        $this->assertTrue(app(OkayToPay::class)->applies($invoice));

        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
        $this->assertStringContainsString('Accounts payable already has', implode(' ', $invoice->okp_reasons));

        // With no OK to pay status of its own, it still cannot be approved.
        $this->setRow($invoice, ['okp_status' => null]);
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        try {
            app(InvoiceApproval::class)->apply($invoice->fresh(), $actor, ['approval_status' => 'approved']);
            $this->fail('Unsettled accounts payable evidence must stop an approval');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Accounts payable already has', implode(' ', $e->errors()['approval_status']));
        }
        Mail::assertNothingSent();
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('settledApEvidence')]
    public function test_a_settled_invoice_is_held_and_never_sent(array $facts): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        $this->setRow($invoice, $facts);

        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
        $this->assertStringContainsString('nothing to approve here', implode(' ', $invoice->okp_reasons));
        Mail::assertNothingSent();
    }

    public function test_a_purchase_already_approved_can_be_resaved_after_ap_enters_it(): void
    {
        config(['leasing.purchase_okp_mode' => 'off']);
        $invoice = $this->ingest($this->order());
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        $invoice = app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);

        config(['leasing.purchase_okp_mode' => 'auto']);
        $this->setRow($invoice, ['ap_status' => 'entered']);
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved', 'notes' => 'Filed']);
        $this->assertSame('Filed', $invoice->refresh()->notes);
    }

    private function breakPurchaseOrder(OrderInvoice $invoice, string $how): void
    {
        $po = DB::table('purchase_orders')->where('id', $invoice->order->purchase_order_id);
        match ($how) {
            'cancelled', 'closed' => $po->update(['status' => $how]),
            'blank status' => $po->update(['status' => '']),
            'unknown status' => $po->update(['status' => 'something_else']),
            'no supplier' => $po->update(['supplier_id' => null]),
            'other supplier' => $po->update(['supplier_id' => Supplier::factory()->create()->id]),
            'line on another' => DB::table('order_items')->where('invoice_id', $invoice->id)
                ->update(['purchase_order_id' => PurchaseOrder::factory()->create()->id]),
        };
    }

    /** @return array<string, array{string, string}> */
    public static function badPurchaseOrders(): array
    {
        return [
            'cancelled' => ['cancelled', 'is not in force'],
            'closed' => ['closed', 'is not in force'],
            'blank status' => ['blank status', 'is not in force'],
            'unknown status' => ['unknown status', 'is not in force'],
            'no supplier' => ['no supplier', 'vendor is not confirmed'],
            'other supplier' => ['other supplier', 'vendor is not confirmed'],
            'line on another' => ['line on another', 'on another purchase order'],
        ];
    }

    #[DataProvider('badPurchaseOrders')]
    public function test_a_purchase_order_that_does_not_agree_holds_and_cannot_be_approved(string $how, string $reason): void
    {
        $invoice = $this->ingest($this->order());
        $this->breakPurchaseOrder($invoice, $how);
        app(OkayToPay::class)->consider($invoice->fresh());

        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);
        $this->assertStringContainsString($reason, implode(' ', $invoice->okp_reasons));

        $this->setRow($invoice, ['okp_status' => null]);
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        try {
            app(InvoiceApproval::class)->apply($invoice->fresh(), $actor, ['approval_status' => 'approved']);
            $this->fail('A purchase order that does not agree must stop an approval');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($reason, implode(' ', $e->errors()['approval_status']));
        }
    }

    public function test_a_line_with_no_purchase_order_of_its_own_is_not_on_another(): void
    {
        $invoice = $this->ingest($this->order());
        $this->assertNull($invoice->items()->first()->purchase_order_id);
        $this->accept($invoice);

        $this->assertSame(1, $this->dispatchDue());
    }

    /** @return array<string, array{string, string}> */
    public static function changesAfterAClaim(): array
    {
        return self::badPurchaseOrders() + [
            'paid by AP' => ['paid', 'nothing to approve here'],
        ];
    }

    #[DataProvider('changesAfterAClaim')]
    public function test_a_change_between_claim_and_handoff_is_caught(string $how, string $reason): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        OkayToPayDelivery::created(fn () => $how === 'paid'
            ? $this->setRow($invoice, ['ap_status' => $how])
            : $this->breakPurchaseOrder($invoice, $how));

        try {
            $this->assertSame(0, $this->dispatchDue());
            Mail::assertNothingSent();
            $delivery = OkayToPayDelivery::firstOrFail();
            $this->assertSame('blocked', $delivery->status);
            $this->assertStringContainsString($reason, $delivery->error);
        } finally {
            OkayToPayDelivery::flushEventListeners();
        }
    }

    public function test_purchase_order_facts_are_in_the_purchase_fingerprint_only(): void
    {
        $evidence = app(OkayToPayAcceptance::class);
        $purchase = $this->ingest($this->order());
        $lease = $this->ingest($this->order(self::AS_LEASE + ['order_number' => 'ORD-LEASE-1']), 'INV-LEASE-1');

        foreach ([[$purchase, true], [$lease, false]] as [$invoice, $changes]) {
            foreach (['cancelled', 'other supplier'] as $how) {
                $before = $evidence->fingerprint($invoice);
                $this->breakPurchaseOrder($invoice, $how);
                $this->assertSame($changes, $before !== $evidence->fingerprint($invoice), $how);
            }
        }
        $this->assertSame(['policy', 'invoice', 'order', 'lines'], array_keys($evidence->snapshot($lease)));
    }

    public function test_every_fact_is_locked_before_the_first_ordinary_read(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Only MySQL shows the locking reads in its SQL.');
        }

        $invoice = $this->ingest($this->order());
        DB::enableQueryLog();
        app(OkayToPayAcceptance::class)->lockFacts($invoice->fresh());
        $queries = collect(DB::getQueryLog())->pluck('query')->skip(1)->values();
        DB::disableQueryLog();

        $locked = $queries->takeWhile(fn ($sql) => str_contains($sql, 'for update'))->implode("\n");
        foreach (['orders', 'suppliers', 'purchase_orders', 'order_items', 'assets', 'order_shipments'] as $table) {
            $this->assertStringContainsString("from `$table`", $locked);
        }
    }

    public function test_a_group_locks_every_invoice_before_checking_the_first(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Only MySQL shows the locking reads in its SQL.');
        }

        config(['leasing.purchase_okp_group_by_order' => true]);
        $order = $this->order();
        $invoices = collect(['INV-A', 'INV-B'])->map(fn ($number) => $this->ingest($order, $number))
            ->map(fn ($invoice) => $this->accept($invoice->refresh()));
        $this->travel(1)->seconds();
        $log = [];
        OkayToPayDelivery::created(function () use (&$log) {
            DB::flushQueryLog();
            DB::enableQueryLog();
        });

        try {
            $this->assertSame(2, app(OkayToPay::class)->sendTogether($invoices));
            $log = collect(DB::getQueryLog())->pluck('query');
        } finally {
            DB::disableQueryLog();
            OkayToPayDelivery::flushEventListeners();
        }
        $this->assertTrue($log->contains(fn ($sql) => str_contains($sql, 'from `order_invoices` where `order_invoices`.`id` in (')
            && str_contains($sql, 'for update')));
    }

    private const HARMFUL = "x\r\n\r\n# Head\u{2028}| a | b |\u{85}[link](https://outside.test) ![img](https://outside.test/i.png) <b>html</b> **bold** _em_ `code` \\| ~~no~~ &lt;i&gt;\u{202E}\u{0}";

    /** @return array<string, array{string}> */
    public static function harmfulValues(): array
    {
        return [
            'everything' => [self::HARMFUL],
            'heading' => ['# Head'],
            'bullet' => ['- item'],
            'plus bullet' => ['+ item'],
            'numbered' => ['1. item'],
            'numbered with bracket' => ['1) item'],
            'quote' => ['> quote'],
            'rule' => ['---'],
            'underline' => ['==='],
            'fence' => ['~~~'],
            'code fence' => ['```'],
            'indented' => ["\t    code"],
            'table' => ["a | b\n:- | -:\n1 | 2"],
            'reference link' => ["[a]: https://outside.test\n\n[a]"],
            'autolink' => ['<https://outside.test>'],
            'html comment' => ['<!-- hidden'],
            'trailing backslash' => ['ends with \\'],
        ];
    }

    /** Every value from a record that a purchase email can show. */
    private function fill(OrderInvoice $invoice, string $value): void
    {
        DB::table('suppliers')->where('id', $invoice->order->supplier_id)->update(['name' => $value, 'notes' => $value]);
        DB::table('orders')->where('id', $invoice->order_id)->update(['order_number' => $value, 'notes' => $value]);
        DB::table('purchase_orders')->where('id', $invoice->order->purchase_order_id)->update(['po_number' => $value]);
        DB::table('order_invoices')->where('id', $invoice->id)->update(['invoice_number' => $value, 'notes' => $value]);
        DB::table('order_items')->where('invoice_id', $invoice->id)->update(['description' => $value]);
        DB::table('assets')->whereIn('id', $invoice->items()->pluck('item_id'))->update(['serial' => $value]);
        config(['leasing.purchase_okp_from_name' => str_replace(["\r", "\n", "\0"], ' ', $value)]);
    }

    private const CUSTOM = <<<'MD'
    **Template bold** [template link](https://example.test/ok)

    {{invoice.invoice_number}}

    {{{invoice.invoice_number}}}

    {{invoice.notes}}

    {{{order.order_number}}}

    {{order.notes}}

    {{order.supplier.name}}

    {{{supplier.name}}}

    {{supplier.notes}}

    {{purchase_order}}

    {{#each lines}}
    {{description}}

    {{{serial}}}

    {{/each}}

    | Item | Serial |
    | :- | :- |
    {{#each lines}}
    | {{description}} | {{{serial}}} |
    {{/each}}

    {{{signature}}}
    MD;

    /** @return array<int, string> every tag, in order */
    private function tags(string $html): array
    {
        preg_match_all('/<\/?[a-z][a-z0-9]*/i', $html, $matches);

        return $matches[0];
    }

    #[DataProvider('harmfulValues')]
    public function test_values_cannot_change_a_purchase_email(string $value): void
    {
        $order = $this->order();
        $invoices = [$this->ingest($order, 'INV-A'), $this->ingest($order, 'INV-B')];

        foreach ([null, self::CUSTOM] as $body) {
            EmailTemplate::where('key', OkayToPayFlow::PURCHASE)->delete();
            if ($body) {
                EmailTemplate::create(['key' => OkayToPayFlow::PURCHASE, 'body' => $body]);
            }
            BaseMailable::flushSubjectCache();
            $build = function (string $text) use ($invoices) {
                foreach ($invoices as $invoice) {
                    $this->fill($invoice, $text);
                }
                $fresh = collect($invoices)->map(fn ($invoice) => $invoice->fresh());

                return [
                    'single' => new OkayToPayMail($fresh[0], flow: OkayToPayFlow::purchase()),
                    'grouped' => new OkayToPayBatchMail($fresh),
                ];
            };

            // Each must be rendered before the records change again.
            $plain = array_map(fn ($mail) => $mail->render(), $build('Plain'));
            foreach ($build($value) as $kind => $mail) {
                $html = $mail->render();
                $subject = $mail->envelope()->subject;
                $label = $kind.($body ? ', custom' : '');

                $this->assertSame($this->tags($plain[$kind]), $this->tags($html), $label);
                $this->assertDoesNotMatchRegularExpression('/(href|src)="[^"]*outside\.test/', $html, $label);
                $this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $subject, $label);
                $this->assertDoesNotMatchRegularExpression('/[\x{85}\x{2028}\x{2029}\x{202E}\x{0}]/u', $html, $label);
                if ($body) {
                    $this->assertMatchesRegularExpression('/<strong[^>]*>Template bold/', $html);
                    $this->assertStringContainsString('href="https://example.test/ok"', $html);
                }
            }
        }
    }

    public function test_cleaned_values_stay_readable(): void
    {
        $invoice = $this->ingest($this->order());
        $this->fill($invoice, 'MBP 14" 16GB/1TB (A_B) [x] *y* a|b R&D -5 #3 1.5 C:\dir');

        $text = html_entity_decode(strip_tags((new OkayToPayMail($invoice->fresh()))->render()), ENT_QUOTES | ENT_HTML5);
        $this->assertGreaterThanOrEqual(4, substr_count($text, 'MBP 14" 16GB/1TB (A_B) [x] *y* a|b R&D -5 #3 1.5 C:\dir'));
    }

    public function test_the_csv_still_holds_the_exact_values_and_stops_formulas(): void
    {
        $invoice = $this->ingest($this->order());
        $this->fill($invoice, '=1+[2]|3');

        $row = str_getcsv(explode("\n", (new OkayToPayMail($invoice->fresh()))->csv())[1], escape: '');
        $this->assertSame("'=1+[2]|3", $row[0]);
        $this->assertSame("'=1+[2]|3", $row[3]);
    }

    public function test_lease_emails_still_show_values_exactly_as_before(): void
    {
        $order = $this->order(self::AS_LEASE);
        $invoices = collect(['INV-A', 'INV-B'])->map(fn ($number) => $this->ingest($order, $number));
        DB::table('order_items')->update(['description' => '**bold** [link](https://outside.test)']);
        $invoices = $invoices->map(fn ($invoice) => $invoice->fresh());

        foreach ([new OkayToPayMail($invoices[0]), new OkayToPayBatchMail($invoices)] as $mail) {
            $html = $mail->render();
            $this->assertMatchesRegularExpression('/<strong[^>]*>bold/', $html);
            $this->assertMatchesRegularExpression('/href="https:\/\/outside\.test"/', $html);
        }

        EmailTemplate::create(['key' => OkayToPayFlow::LEASE, 'body' => '{{#each lines}}{{description}}{{/each}}']);
        $this->assertMatchesRegularExpression('/<strong[^>]*>bold/', (new OkayToPayMail($invoices[0]))->render());
    }

    /** A matching purchase nobody has considered, so its OK to pay status is null. */
    private function unconsidered(array $facts = [], ?Order $order = null, string $number = 'INV-BUY-1'): OrderInvoice
    {
        config(['leasing.purchase_okp_mode' => 'off']);
        $invoice = $this->ingest($order ?? $this->order(), $number);
        config(['leasing.purchase_okp_mode' => 'auto']);
        $this->assertNull($invoice->okp_status);
        if ($facts) {
            $this->setRow($invoice, $facts);
        }

        return $invoice->refresh();
    }

    private function assertRefusedByQueueAndApi(OrderInvoice $invoice, ?string $approvedAt = null, ?string $reason = null, ?User $actor = null): void
    {
        $actor ??= User::factory()->superuser()->create();
        $before = $invoice->fresh()->only(['approval_status', 'approved_at', 'approved_by', 'okp_status']);

        $this->actingAs($actor, 'web')
            ->patch(route('reports.procurement.invoice-approval.update', $invoice->id), ['approval_status' => 'approved'])
            ->assertSessionHasErrors('approval_status');
        if ($reason) {
            $this->assertStringContainsString($reason, implode(' ', session('errors')->get('approval_status')));
        }
        $this->assertEquals($before, $invoice->fresh()->only(array_keys($before)));

        $response = $this->actingAsForApi($actor)
            ->patchJson(route('api.order-invoices.approval', $invoice->id), array_filter([
                'approval_status' => 'approved', 'approved_at' => $approvedAt,
            ]))
            ->assertStatus(422);
        if ($reason) {
            $this->assertStringContainsString($reason, implode(' ', $response->json('messages.approval_status') ?? []));
        }
        $this->assertEquals($before, $invoice->fresh()->only(array_keys($before)));
        Mail::assertNothingSent();
    }

    private function inState(string $state): OrderInvoice
    {
        if ($state === 'null') {
            return $this->unconsidered();
        }

        $invoice = $this->ingest($this->order());
        if ($state !== 'held') {
            $this->accept($invoice);
        }
        if ($state === 'disputed') {
            $actor = User::factory()->superuser()->create();
            $this->actingAs($actor);
            app(InvoiceApproval::class)->apply($invoice->refresh(), $actor, ['approval_status' => 'disputed']);
        }

        return $invoice->refresh();
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function selfRecordedPayments(): array
    {
        $settled = [
            'paid' => ['status' => 'paid'],
            'partially paid' => ['status' => 'partially_paid', 'paid_at' => '2026-09-12', 'paid_amount' => 10],
            'scheduled' => ['status' => 'scheduled'],
            'voided' => ['status' => 'voided'],
            'paid date' => ['paid_at' => '2026-09-12'],
            'paid amount' => ['paid_amount' => 105],
            'voided with a date' => ['status' => 'voided', 'paid_at' => '2026-09-12'],
            'on hold with a date' => ['status' => 'on_hold', 'paid_at' => '2026-09-12'],
            'paid with no amount' => ['status' => 'paid', 'paid_amount' => 0],
            'everything' => ['status' => 'paid', 'paid_at' => '2026-09-12', 'paid_amount' => 105,
                'voucher_number' => 'V-1', 'payment_method' => 'EFT', 'payment_reference' => 'R-1'],
        ];
        $unsettled = [
            'entered with a method' => ['status' => 'entered', 'payment_method' => 'EFT'],
            'on hold with no amount' => ['status' => 'on_hold', 'paid_amount' => 0],
            'voucher with a reference' => ['voucher_number' => 'V-1', 'payment_reference' => 'R-1'],
            'method' => ['payment_method' => 'EFT'],
            'reference' => ['payment_reference' => 'R-1'],
            'negative amount' => ['paid_amount' => -1],
        ];

        $cases = [];
        foreach (['null', 'held', 'queued', 'disputed'] as $state) {
            foreach ($settled as $name => $payment) {
                $cases["$state, $name"] = [$state, $payment, 'nothing to approve here'];
            }
            foreach ($unsettled as $name => $payment) {
                $cases["$state, $name"] = [$state, $payment, 'Accounts payable already has'];
            }
        }

        return $cases;
    }

    /** @param  array<string, mixed>  $payment */
    #[DataProvider('selfRecordedPayments')]
    public function test_one_person_cannot_record_a_payment_and_then_approve_on_it(string $state, array $payment, string $reason): void
    {
        $this->travelTo('2026-10-01 12:00:00');
        $invoice = $this->inState($state);
        $before = $invoice->only(['approval_status', 'approved_at', 'approved_by', 'okp_status', 'okp_reasons', 'okp_send_after']);
        $actor = User::factory()->create(['permissions' => json_encode(['procurement.view' => '1', 'procurement.edit' => '1'])]);

        $this->actingAsForApi($actor)
            ->patchJson(route('api.order-invoices.payment', $invoice->id), $payment)
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertEquals($before, $invoice->refresh()->only(array_keys($before)));

        $this->assertRefusedByQueueAndApi($invoice, null, $reason, $actor);
        $this->assertRefusedByQueueAndApi($invoice, '2026-09-12', $reason, $actor);
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function claimsElsewhere(): array
    {
        return [
            'the same number, row gone' => ['key'],
            'another row with the number, under an old key' => ['row'],
            'a deleted row that once had the number' => ['followed'],
        ];
    }

    private function claimElsewhere(OrderInvoice $invoice, string $where): void
    {
        $key = OkayToPayHistory::identityKey($invoice->order->supplier_id, $invoice->invoice_number);
        $id = 999999;

        if ($where === 'row') {
            $id = OrderInvoice::factory()->create([
                'order_id' => Order::factory()->create(['order_number' => 'ORD-TWIN', 'supplier_id' => $invoice->order->supplier_id])->id,
                'invoice_number' => ' '.strtolower($invoice->invoice_number).' ', 'approval_status' => 'pending', 'okp_status' => null,
            ])->id;
        } elseif ($where === 'followed') {
            OkayToPayFlow::add($id, $key, OkayToPayFlow::PURCHASE, 0);
        }

        // Saved with its payer, so only the claim itself can be what stops it.
        DB::table('okay_to_pay_deliveries')->insert([
            'invoice_id' => $id, 'invoice_key' => $where === 'key' ? $key : 'old-key', 'flow' => OkayToPayFlow::PURCHASE, 'lessor_id' => 0,
            'acceptance_id' => 999999, 'fingerprint' => str_repeat('0', 64), 'status' => 'uncertain', 'recipients' => '', 'cc' => '',
            'payload' => '{}', 'payload_digest' => '', 'routing_digest' => '', 'claimed_at' => now(),
        ]);
    }

    #[DataProvider('claimsElsewhere')]
    public function test_a_claim_anywhere_with_the_same_identity_stops_every_step(string $where): void
    {
        $reserved = 'A delivery attempt has already been reserved';
        $invoice = $this->ingest($this->order());
        $this->claimElsewhere($invoice, $where);

        try {
            $this->accept($invoice->refresh());
            $this->fail('A claim elsewhere must stop acceptance');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($reserved, implode(' ', $e->errors()['decision']));
        }
        $this->assertRefusedByQueueAndApi($invoice, null, $reserved);
        $this->setRow($invoice, ['okp_status' => null]);
        $this->assertRefusedByQueueAndApi($invoice, null, $reserved);
    }

    #[DataProvider('claimsElsewhere')]
    public function test_a_claim_elsewhere_stops_a_queued_invoice_being_claimed(string $where): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        $this->claimElsewhere($invoice, $where);

        $this->assertFalse(app(OkayToPay::class)->send($invoice->refresh()));
        $this->assertStringContainsString('already been reserved', implode(' ', $invoice->refresh()->okp_reasons));
        $this->assertFalse(OkayToPayDelivery::where('invoice_id', $invoice->id)->exists());
        Mail::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function claimsThatCanAppearLater(): array
    {
        return array_diff_key(self::claimsElsewhere(), ['the same number, row gone' => true]);
    }

    #[DataProvider('claimsThatCanAppearLater')]
    public function test_a_claim_elsewhere_that_appears_after_ours_stops_the_handoff(string $where): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        OkayToPayDelivery::created(fn () => $this->claimElsewhere($invoice, $where));

        try {
            $this->assertSame(0, $this->dispatchDue());
            Mail::assertNothingSent();
            $delivery = OkayToPayDelivery::where('invoice_id', $invoice->id)->firstOrFail();
            $this->assertSame('blocked', $delivery->status);
            $this->assertStringContainsString('already been reserved', $delivery->error);
        } finally {
            OkayToPayDelivery::flushEventListeners();
        }
    }

    public function test_approving_again_after_pending_gets_the_same_checks(): void
    {
        config(['leasing.purchase_okp_mode' => 'review']);
        $invoice = $this->accept($this->ingest($this->order()));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        $approval = app(InvoiceApproval::class);
        $approval->apply($invoice, $actor, ['approval_status' => 'approved']);
        $approval->apply($invoice, $actor, ['approval_status' => 'pending']);

        $this->breakPurchaseOrder($invoice, 'closed');
        $this->assertRefusedByQueueAndApi($invoice, null, 'is not in force');
    }

    public function test_an_ordinary_approval_taken_back_is_not_exempt_once_purchases_are_on(): void
    {
        $invoice = $this->unconsidered();
        config(['leasing.purchase_okp_mode' => 'off']);
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'pending']);

        config(['leasing.purchase_okp_mode' => 'auto']);
        $this->assertRefusedByQueueAndApi($invoice, null, 'historical approval');
    }

    public function test_a_sent_purchase_is_not_exempt_after_a_dispute(): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        $this->assertSame(1, $this->dispatchDue());
        $actor = User::factory()->superuser()->create();
        $this->setRow($invoice, ['approved_at' => '2026-09-12 00:00:00', 'approved_by' => $actor->id, 'approval_status' => 'disputed']);
        $this->actingAs($actor);

        // The same signature, so the rule that protects it has nothing to refuse.
        $this->expectException(ValidationException::class);
        app(InvoiceApproval::class)->apply($invoice->refresh(), $actor, ['approval_status' => 'approved'], Carbon::parse('2026-09-12'));
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidSettings(): array
    {
        return [
            'mode' => ['mode', 'Auto'],
            'mode with a space' => ['mode', 'off '],
            'cutoff is not a date' => ['invoices_from', 'soon'],
            'cutoff is not a real date' => ['invoices_from', '2026-02-31'],
            'wait is not a number' => ['review_hours', 'soon'],
            'wait is negative' => ['review_hours', '-1'],
            'receipt mode' => ['acceptance_mode', 'maybe'],
            'from address' => ['from_address', 'not an address'],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_an_invalid_setting_holds_purchases_and_never_turns_the_checks_off(string $name, mixed $value): void
    {
        $ready = $this->accept($this->ingest($this->order()));
        $waiting = $this->unconsidered(order: $this->order(['order_number' => 'ORD-BUY-2']), number: 'INV-BUY-2');
        config(['leasing.purchase_okp_'.$name => $value]);

        $this->assertSame(0, $this->dispatchDue());
        $this->assertSame(OkayToPay::HELD, $ready->refresh()->okp_status);
        $this->assertStringContainsString('setting is not valid', implode(' ', $ready->okp_reasons));
        $this->assertRefusedByQueueAndApi($waiting, null, 'setting is not valid');
        $this->assertRefusedByQueueAndApi($ready, null, 'setting is not valid');
    }

    public function test_the_wait_is_read_as_it_was_set(): void
    {
        $name = 'PURCHASE_OKP_REVIEW_HOURS';
        $_ENV[$name] = $_SERVER[$name] = 'soon';

        try {
            $this->assertSame('soon', (require config_path('leasing.php'))['purchase_okp_review_hours']);
        } finally {
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    public function test_an_invalid_lease_mode_still_means_off(): void
    {
        config(['leasing.okp_mode' => 'Auto']);

        $this->assertSame('off', OkayToPayFlow::lease()->mode());
        $this->assertNull($this->ingest($this->order(self::AS_LEASE))->okp_status);
    }

    public function test_a_dated_approval_never_releases_a_purchase(): void
    {
        $this->travelTo('2026-10-01 12:00:00');
        config(['leasing.purchase_okp_mode' => 'review']);
        $invoice = $this->accept($this->ingest($this->order()));

        foreach (['2026-09-12', '2026-10-01'] as $date) {
            $this->actingAsForApi(User::factory()->superuser()->create())
                ->patchJson(route('api.order-invoices.approval', $invoice->id), ['approval_status' => 'approved', 'approved_at' => $date])
                ->assertStatus(422);
        }
        $this->assertSame('pending', $invoice->refresh()->approval_status);
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingSent();

        // It was only the date that was refused.
        $this->patchJson(route('api.order-invoices.approval', $invoice->id), ['approval_status' => 'approved'])->assertOk();
        $this->assertSame(1, $this->dispatchDue());
    }

    public function test_a_dated_approval_outside_the_purchase_flow_is_unchanged(): void
    {
        $this->travelTo('2026-10-01 12:00:00');
        $lease = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $off = $this->unconsidered(order: $this->order(['order_number' => 'ORD-BUY-2']), number: 'INV-BUY-2');
        config(['leasing.purchase_okp_mode' => 'off']);
        $this->actingAsForApi(User::factory()->superuser()->create());

        foreach ([$lease, $off] as $invoice) {
            $this->patchJson(route('api.order-invoices.approval', $invoice->id), ['approval_status' => 'approved', 'approved_at' => '2026-09-12'])
                ->assertOk();
            $this->assertSame('2026-09-12', $invoice->refresh()->approved_at->toDateString());
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function outsideThePurchaseFlow(): array
    {
        return [
            'off' => [['leasing.purchase_okp_mode' => 'off']],
            'no cutoff' => [['leasing.purchase_okp_invoices_from' => '']],
            'before the cutoff' => [['leasing.purchase_okp_invoices_from' => '2026-09-11']],
            'account off the list' => [['leasing.purchase_okp_funding_accounts' => []]],
        ];
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('outsideThePurchaseFlow')]
    public function test_outside_the_purchase_flow_approval_is_unchanged_whatever_ap_says(array $settings): void
    {
        $order = $this->order();
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        foreach (['entered', 'scheduled', 'voided', 'paid'] as $i => $status) {
            $invoice = OrderInvoice::factory()->create([
                'order_id' => $order->id, 'invoice_number' => 'INV-OUT-'.$i, 'invoice_date' => '2026-09-10',
                'approval_status' => 'pending', 'okp_status' => null,
            ]);
            $this->setRow($invoice, ['ap_status' => $status]);
            config($settings);
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
            $this->assertSame('approved', $invoice->refresh()->approval_status);
        }
    }

    /** @return array<string, array{string}> */
    public static function purchaseOrdersInForce(): array
    {
        return ['open' => ['open'], 'amended' => ['amended']];
    }

    #[DataProvider('purchaseOrdersInForce')]
    public function test_an_open_or_amended_purchase_order_can_be_approved_and_sent(string $status): void
    {
        $order = $this->order();
        DB::table('purchase_orders')->where('id', $order->purchase_order_id)->update(['status' => $status]);
        $invoice = $this->accept($this->ingest($order));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        $this->assertSame(1, $this->dispatchDue());
    }

    #[DataProvider('badPurchaseOrders')]
    public function test_the_queue_and_the_api_refuse_a_purchase_order_that_does_not_agree(string $how): void
    {
        $invoice = $this->unconsidered();
        $this->breakPurchaseOrder($invoice, $how);

        // So that only the purchase order can be what refuses it.
        $reasons = app(OkayToPay::class)->mismatches($invoice, requireAcceptance: false);
        $this->assertCount(1, $reasons, implode(' ', $reasons));
        $this->assertRefusedByQueueAndApi($invoice);
    }

    /** @return array<string, array{string, string}> */
    public static function unknownValues(): array
    {
        return [
            'order status' => ['order status', 'order status is not recognised'],
            'blank order status' => ['blank order status', 'order status is not recognised'],
            'invoice type' => ['invoice type', 'invoice type is not recognised'],
            'approval status' => ['approval status', 'approval status is not recognised'],
            'invoice date' => ['invoice date', 'has no date'],
            'account payee' => ['account payee', 'does not clearly show'],
            'asset status' => ['asset status', 'has no status'],
        ];
    }

    #[DataProvider('unknownValues')]
    public function test_an_unknown_value_is_never_taken_as_safe(string $what, string $reason): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        match ($what) {
            'order status' => DB::table('orders')->where('id', $invoice->order_id)->update(['status' => 'something_else']),
            'blank order status' => DB::table('orders')->where('id', $invoice->order_id)->update(['status' => '']),
            'invoice type' => $this->setRow($invoice, ['invoice_type' => 'something_else']),
            'approval status' => $this->setRow($invoice, ['approval_status' => 'something_else']),
            'invoice date' => $this->setRow($invoice, ['invoice_date' => null]),
            'account payee' => DB::table('supplier_accounts')->where('key', 'purchase_admin')->update(['payee' => 'something_else']),
            'asset status' => DB::table('status_labels')->where('id', $invoice->items()->first()->item->status_id)->update(['deleted_at' => now()]),
        };
        SupplierAccounts::flush();
        OkayToPayFlowRecord::query()->toBase()->delete();

        $this->assertStringContainsString($reason, implode(' ', app(OkayToPay::class)->mismatches($invoice->fresh(), requireAcceptance: false)));
        $this->assertSame(0, $this->dispatchDue());

        $this->setRow($invoice, ['okp_status' => null]);
        OkayToPayFlowRecord::query()->toBase()->delete();
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        try {
            app(InvoiceApproval::class)->apply($invoice->fresh(), $actor, ['approval_status' => 'approved']);
            $this->fail('An unknown value must not let an approval through');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($reason, implode(' ', $e->errors()['approval_status']));
        }
        Mail::assertNothingSent();
    }

    public function test_an_unrecognised_settlement_reason_counts_as_told(): void
    {
        config(['leasing.purchase_okp_mode' => 'off']);
        $invoice = $this->ingest($this->order());
        $this->settle($invoice, 'something_else');

        $this->assertApprovalRefused($invoice->refresh());
    }

    private function contradict(Order $order, string $how, bool $undo = false): void
    {
        $account = DB::table('supplier_accounts')->where('key', 'purchase_admin');
        match ($how) {
            'schedule' => $order->refresh()->update(['lease_schedule' => $undo ? null : '700100-009']),
            'schedule with no lessor' => $order->refresh()->update(['lease_schedule' => $undo ? null : '999999-001']),
            'alias' => $order->refresh()->update(['funding_account' => $undo ? 'purchase_admin' : 'purchase']),
            'on the lease list' => config(['leasing.okp_funding_accounts' => $undo
                ? ['lease_admin', 'lease_curriculum'] : ['lease_admin', 'purchase_admin']]),
            'unlisted, on a schedule' => [
                config(['leasing.purchase_okp_funding_accounts' => $undo ? ['purchase_admin'] : []]),
                $order->refresh()->update(['lease_schedule' => $undo ? null : '700100-009']),
            ],
            'account retired' => $account->update(['active' => $undo]),
            'account missing' => DB::table('supplier_accounts')->where('key', $undo ? 'gone' : 'purchase_admin')
                ->update(['key' => $undo ? 'purchase_admin' : 'gone']),
            'account billed to a lessor' => $account->update(['payee' => $undo ? 'ecu' : 'csi']),
            'account is a lease' => $account->update(['kind' => $undo ? 'purchase' : 'lease']),
        };
        SupplierAccounts::flush();
        Preferences::flush();
    }

    /** @return array<string, array{string}> */
    public static function contradictions(): array
    {
        return array_map(fn ($how) => [$how], [
            'schedule' => 'schedule', 'schedule with no lessor' => 'schedule with no lessor', 'alias' => 'alias',
            'on the lease list' => 'on the lease list', 'unlisted, on a schedule' => 'unlisted, on a schedule',
            'account retired' => 'account retired', 'account missing' => 'account missing',
            'account billed to a lessor' => 'account billed to a lessor', 'account is a lease' => 'account is a lease',
        ]);
    }

    #[DataProvider('contradictions')]
    public function test_a_contradiction_cannot_take_a_purchase_out_of_the_approval_checks(string $how): void
    {
        $invoice = $this->unconsidered();
        $this->contradict($invoice->order, $how);
        $this->assertFalse(OkayToPayFlow::for($invoice->fresh())->forPurchases());
        $this->assertRefusedByQueueAndApi($invoice->fresh(), null, 'does not clearly show');

        $this->contradict($invoice->order, $how, undo: true);
        $this->assertTrue(OkayToPayFlow::for($invoice->fresh())->forPurchases());
        $this->assertRefusedByQueueAndApi($invoice->fresh(), null, 'acceptance evidence is missing');
    }

    #[DataProvider('contradictions')]
    public function test_a_contradiction_changes_nothing_outside_the_purchase_settings(string $how): void
    {
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        $outside = [
            'off' => ['leasing.purchase_okp_mode' => 'off'],
            'no cutoff' => ['leasing.purchase_okp_invoices_from' => ''],
            'before the cutoff' => ['leasing.purchase_okp_invoices_from' => '2026-09-11'],
        ];
        // With no lease cutoff either, only the purchase rule could stop it.
        config(['leasing.okp_invoices_from' => '']);

        foreach ($outside as $name => $settings) {
            $order = $this->order(['order_number' => 'ORD-'.$name]);
            $invoice = $this->unconsidered(order: $order, number: 'INV-'.$name);
            $this->contradict($order, $how);
            config(['leasing.purchase_okp_mode' => 'auto', 'leasing.purchase_okp_invoices_from' => '2026-09-10', ...$settings]);
            app(InvoiceApproval::class)->apply($invoice->fresh(), $actor, ['approval_status' => 'approved']);
            $this->assertSame('approved', $invoice->fresh()->approval_status, $name);
            $this->contradict($order, $how, undo: true);
            config(['leasing.purchase_okp_invoices_from' => '2026-09-10']);
        }
    }

    /** @return array<string, array{array<string, ?string>, array<int, string>}> */
    public static function notPurchases(): array
    {
        return [
            'a lease' => [self::AS_LEASE, ['purchase_admin']],
            'a lease whose account is also on the purchase list' => [self::AS_LEASE, ['purchase_admin', 'lease_admin']],
            'a lease account with no schedule' => [['funding_account' => 'lease_admin'], ['purchase_admin']],
            'an unknown account' => [['funding_account' => 'made_up'], ['purchase_admin']],
        ];
    }

    /**
     * @param  array<string, ?string>  $facts
     * @param  array<int, string>  $listed
     */
    #[DataProvider('notPurchases')]
    public function test_an_order_with_no_purchase_evidence_is_approved_as_before(array $facts, array $listed): void
    {
        config(['leasing.okp_invoices_from' => '', 'leasing.purchase_okp_funding_accounts' => $listed]);
        $invoice = $this->unconsidered(order: $this->order($facts));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);

        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        $invoice->refresh()->order->update(['supplier_id' => Supplier::factory()->create()->id]);
        $invoice->refresh()->update(['invoice_date' => '2026-09-20']);
        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    /** Approved and waiting, with nothing sent: review mode sends on the next pass. */
    private function approvedAndUnsent(): OrderInvoice
    {
        config(['leasing.purchase_okp_mode' => 'review']);
        $invoice = $this->accept($this->ingest($this->order()));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);

        return $invoice->refresh();
    }

    private function assertReopened(OrderInvoice $invoice): void
    {
        $invoice = $invoice->fresh();
        $this->assertSame('pending', $invoice->approval_status);
        $this->assertNull($invoice->approved_at);
        $this->assertNull($invoice->approved_by);
        $this->assertTrue(Actionlog::where('item_type', OrderInvoice::class)->where('item_id', $invoice->id)
            ->where('log_meta', 'like', '%"approval_status":{"old":"approved","new":"pending"}%')->exists());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function factEdits(): array
    {
        return [
            'account cleared' => ['order', ['funding_account' => null]],
            'another purchase account' => ['order', ['funding_account' => 'purchase_curriculum']],
            'a lease account' => ['order', ['funding_account' => 'lease_admin', 'lease_schedule' => '700100-009']],
            'schedule' => ['order', ['lease_schedule' => '700100-009']],
            'supplier' => ['order', ['supplier_id' => null]],
            'date before the cutoff' => ['invoice', ['invoice_date' => '2026-09-01']],
            'date after the cutoff' => ['invoice', ['invoice_date' => '2026-09-20']],
            'date cleared' => ['invoice', ['invoice_date' => null]],
            'type' => ['invoice', ['invoice_type' => 'credit']],
            'number' => ['invoice', ['invoice_number' => 'INV-CHANGED']],
        ];
    }

    /** @param  array<string, mixed>  $changes */
    #[DataProvider('factEdits')]
    public function test_editing_an_approved_unsent_purchase_takes_the_approval_back(string $model, array $changes): void
    {
        $invoice = $this->approvedAndUnsent();
        $records = OkayToPayFlowRecord::count();
        ($model === 'order' ? $invoice->order : $invoice)->update($changes);

        $this->assertReopened($invoice);
        $this->assertSame(OkayToPay::HELD, $invoice->fresh()->okp_status);
        $this->assertGreaterThanOrEqual($records, OkayToPayFlowRecord::count());
        $this->assertNotNull(app(OkayToPayAcceptance::class)->latest($invoice));
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingSent();
    }

    /**
     * Approved the ordinary way while these facts keep it outside the rules.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $facts
     */
    private function approvedOutside(array $order = [], array $facts = []): OrderInvoice
    {
        // Nothing handles a lease here, so one is approved the ordinary way.
        config(['leasing.okp_invoices_from' => '', 'leasing.purchase_okp_funding_accounts' => ['purchase_admin']]);
        $invoice = $this->unconsidered();
        $this->setRow($invoice, $facts + ['notes' => null]);
        DB::table('orders')->where('id', $invoice->order_id)->update($order + ['notes' => null]);
        $this->assertFalse(app(OkayToPay::class)->coversPurchase($invoice->fresh()));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        // With no account, only before purchases were turned on.
        config(['leasing.purchase_okp_mode' => blank($invoice->fresh()->order->funding_account) ? 'off' : 'auto']);
        app(InvoiceApproval::class)->apply($invoice->fresh(), $actor, ['approval_status' => 'approved']);
        config(['leasing.purchase_okp_mode' => 'auto']);

        return $invoice->fresh();
    }

    /** It is blocked for good, whoever does what to it next. */
    private function assertNeverSendable(OrderInvoice $invoice): void
    {
        $settlements = OkayToPayLegacySettlement::where('invoice_id', $invoice->id)->count();
        $this->assertSame(1, $settlements);
        app(OkayToPay::class)->consider($invoice->fresh());
        $this->assertFalse(app(OkayToPay::class)->send($invoice->fresh()));
        $this->assertSame(0, $this->dispatchDue());
        if (! $invoice->fresh()->isApproved()) {
            // An order left with a contradiction is refused for that first.
            $this->assertRefusedByQueueAndApi($invoice->fresh());
        }
        $this->assertTrue(OkayToPayHistory::blocked($invoice->fresh()));
        $this->assertSame($settlements, OkayToPayLegacySettlement::where('invoice_id', $invoice->id)->count());
        Mail::assertNothingSent();
    }

    private const BLANK = ['funding_account' => null, 'lease_schedule' => null];

    /**
     * How it started outside, then the edit that brings it in.
     *
     * @return array<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, mixed>}>
     */
    private static function waysInFacts(): array
    {
        return [
            'date' => [[], ['invoice_date' => '2026-09-01'], [], ['invoice_date' => '2026-09-20']],
            'type' => [[], ['invoice_type' => 'credit'], [], ['invoice_type' => 'standard']],
            'schedule' => [['funding_account' => 'purchase_curriculum'], [], ['lease_schedule' => '999999-001'], []],
            'lease to purchase' => [self::AS_LEASE, [], self::AS_PURCHASE, []],
            'lease account, schedule kept' => [self::AS_LEASE, [], ['funding_account' => 'purchase_admin'], []],
            'unlisted account' => [['funding_account' => 'purchase_curriculum'], [], ['funding_account' => 'purchase_admin'], []],
            'unknown account' => [['funding_account' => 'made_up'], [], ['funding_account' => 'purchase_admin'], []],
            'account and supplier' => [['funding_account' => 'purchase_curriculum'], [], ['funding_account' => 'purchase_admin', 'supplier_id' => null], []],
            'blank account and quote' => [self::BLANK, [], ['funding_account' => 'purchase_admin', 'quote_total' => 9000], []],
            'blank account and schedule' => [self::BLANK, [], ['funding_account' => 'purchase_admin', 'lease_schedule' => '999999-001'], []],
            'blank account and date' => [self::BLANK, [], ['funding_account' => 'purchase_admin'], ['invoice_date' => '2026-09-20']],
            'blank account and total' => [self::BLANK, [], ['funding_account' => 'purchase_admin'], ['total' => 106]],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function waysIn(): array
    {
        $cases = [];
        foreach (array_keys(self::waysInFacts()) as $way) {
            foreach (['saved', 'saved quietly', 'in bulk', 'invoice first', 'order first'] as $how) {
                $cases["$way, $how"] = [$way, $how];
            }
        }

        return $cases;
    }

    #[DataProvider('waysIn')]
    public function test_bringing_an_approved_invoice_into_the_rules_takes_its_approval_back(string $way, string $how): void
    {
        [$outsideOrder, $outsideInvoice, $order, $facts] = self::waysInFacts()[$way];
        $invoice = $this->approvedOutside($outsideOrder, $outsideInvoice);
        $save = fn ($model, array $changes, bool $quietly = false) => $changes === [] ? null
            : ($quietly ? $model->fresh()->forceFill($changes)->saveQuietly() : $model->fresh()->forceFill($changes)->save());

        // Every one is a single transaction, however many saves it has.
        DB::transaction(fn () => match ($how) {
            'saved', 'invoice first' => [$save($invoice, $facts), $save($invoice->order, $order)],
            'order first' => [$save($invoice->order, $order), $save($invoice, $facts)],
            'saved quietly' => [$save($invoice, $facts, true), $save($invoice->order, $order, true)],
            'in bulk' => OkayToPayEdits::during([$invoice->order_id], function () use ($invoice, $order, $facts) {
                DB::table('order_invoices')->where('id', $invoice->id)->update($facts + ['updated_at' => now()]);
                DB::table('orders')->where('id', $invoice->order_id)->update($order + ['updated_at' => now()]);
            }),
        });

        $this->assertTrue(app(OkayToPay::class)->coversPurchase($invoice->fresh()));
        $this->assertReopened($invoice);
        $this->assertNeverSendable($invoice);
    }

    /** @return array<string, array{string}> */
    public static function routesIn(): array
    {
        $routes = ['date, invoice form', 'date, re-post', 'type, re-post', 'schedule, vendor response API', 'schedule, send to vendor API',
            'schedule, send to vendor form', 'unlisted account, vendor response API', 'lease account, send to vendor API',
            'blank account and quote, vendor response API', 'blank account and quote, send to vendor form'];

        return array_combine($routes, array_map(fn ($route) => [$route], $routes));
    }

    #[DataProvider('routesIn')]
    public function test_every_route_into_the_rules_takes_the_approval_back(string $route): void
    {
        [$what, $how] = explode(', ', $route);
        $invoice = match ($what) {
            'date' => $this->approvedOutside([], ['invoice_date' => '2026-09-01']),
            'type' => $this->approvedOutside([], ['invoice_type' => 'credit']),
            'lease account' => $this->approvedOutside(self::AS_LEASE),
            'blank account and quote' => $this->approvedOutside(self::BLANK),
            default => $this->approvedOutside(['funding_account' => 'purchase_curriculum']),
        };
        $order = $invoice->order;
        $actor = User::factory()->superuser()->create();
        $body = match ($what) {
            'schedule' => ['lease_schedule' => '999999-001'],
            'blank account and quote' => ['funding_account' => 'purchase_admin', 'quote_total' => 9000],
            default => ['funding_account' => 'purchase_admin'],
        };

        match ($how) {
            'invoice form' => $this->actingAs($actor, 'web')->put(route('orders.invoices.update', [$order->id, $invoice->id]), [
                'invoice_number' => $invoice->invoice_number, 'invoice_date' => '2026-09-20',
                'subtotal' => 100, 'tax_gst' => 5, 'tax_pst' => 0, 'shipping' => 0, 'total' => 105,
            ]),
            're-post' => $this->ingest($order, asset: $invoice->items()->first()->item),
            'vendor response API' => $this->actingAsForApi($actor)
                ->postJson(route('api.orders.vendor-response', $order->id), $body + ['step' => 'sent'])->assertOk(),
            'send to vendor API' => $this->actingAsForApi($actor)
                ->postJson(route('api.orders.send-vendor', $order->id), $body + ['test' => true]),
            'send to vendor form' => $this->actingAs($actor, 'web')
                ->post(route('orders.send-vendor', $order->id), $body + ['test' => true]),
        };
        // Sending to the vendor has an email of its own.
        Mail::fake();

        $this->assertTrue(app(OkayToPay::class)->coversPurchase($invoice->fresh()));
        $this->assertReopened($invoice);
        $this->assertNeverSendable($invoice);
    }

    /** @return array<string, array{string}> */
    public static function blankFills(): array
    {
        $ways = ['saved', 'saved quietly', 'in bulk', 'vendor response API', 'send to vendor form'];

        return array_combine($ways, array_map(fn ($way) => [$way], $ways));
    }

    private function fillBlankAccount(OrderInvoice $invoice, string $how): void
    {
        $order = $invoice->fresh()->order;
        $actor = User::factory()->superuser()->create();
        $account = ['funding_account' => 'purchase_admin'];
        match ($how) {
            'saved' => $order->update($account),
            'saved quietly' => $order->forceFill($account)->saveQuietly(),
            'in bulk' => OkayToPayEdits::during([$order->id], fn () => DB::table('orders')->where('id', $order->id)->update($account)),
            'vendor response API' => $this->actingAsForApi($actor)
                ->postJson(route('api.orders.vendor-response', $order->id), $account + ['step' => 'sent'])->assertOk(),
            'send to vendor form' => $this->actingAs($actor, 'web')
                ->post(route('orders.send-vendor', $order->id), $account + ['test' => true]),
        };
        // Sending to the vendor has an email of its own.
        Mail::fake();
    }

    #[DataProvider('blankFills')]
    public function test_filling_in_a_blank_account_takes_the_approval_back(string $how): void
    {
        $invoice = $this->approvedOutside(self::BLANK);
        $this->fillBlankAccount($invoice, $how);

        $this->assertTrue(app(OkayToPay::class)->coversPurchase($invoice->fresh()));
        $this->assertReopened($invoice);
        $this->assertNeverSendable($invoice);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function accountEdits(): array
    {
        return [
            'blank to a lease' => [self::BLANK, self::AS_LEASE],
            'blank to unknown' => [self::BLANK, ['funding_account' => 'made_up']],
            'a lease to null' => [self::AS_LEASE, ['funding_account' => null]],
            'a lease to empty' => [self::AS_LEASE, ['funding_account' => '']],
            'a lease to spaces' => [self::AS_LEASE, ['funding_account' => '   ']],
            'unknown to blank' => [['funding_account' => 'made_up'], self::BLANK],
            'a trailing space removed' => [['funding_account' => 'purchase_admin '], ['funding_account' => 'purchase_admin']],
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    #[DataProvider('accountEdits')]
    public function test_an_account_change_into_or_out_of_coverage_takes_the_approval_back(array $before, array $after): void
    {
        $invoice = $this->approvedOutside($before);
        $invoice->order->forceFill($after)->save();

        $this->assertReopened($invoice);
        $this->assertNeverSendable($invoice);
    }

    public function test_one_kind_of_blank_account_is_the_same_as_another(): void
    {
        $invoice = $this->approvedOutside(self::BLANK);
        foreach (['', '   ', null] as $blank) {
            $invoice->fresh()->order->forceFill(['funding_account' => $blank])->save();
            $this->assertSame('approved', $invoice->fresh()->approval_status);
        }
    }

    public function test_editing_while_the_account_is_blank_takes_the_approval_back_at_the_first_step(): void
    {
        $invoice = $this->approvedOutside(self::BLANK);
        $invoice->fresh()->update(['invoice_date' => '2026-09-20']);
        $this->assertReopened($invoice);
        $this->assertStringContainsString('Set the account first', $this->refusal($invoice->fresh()));

        $invoice->fresh()->order->update(['funding_account' => 'purchase_admin']);
        $this->assertSame('pending', $invoice->fresh()->approval_status);
        $this->assertNeverSendable($invoice);
    }

    public function test_blanking_another_account_takes_the_approval_back_at_the_first_step(): void
    {
        $invoice = $this->approvedOutside(self::AS_LEASE);
        $invoice->fresh()->order->update(self::BLANK);
        $this->assertReopened($invoice);
        $this->assertStringContainsString('Set the account first', $this->refusal($invoice->fresh()));

        $invoice->fresh()->order->update(['funding_account' => 'purchase_admin']);
        $this->assertSame('pending', $invoice->fresh()->approval_status);
        $this->assertNeverSendable($invoice);
    }

    /** Why it cannot be approved, or nothing if it was. */
    private function refusal(OrderInvoice $invoice): string
    {
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        try {
            app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        } catch (ValidationException $e) {
            return implode(' ', $e->errors()['approval_status']);
        }

        return '';
    }

    /** @return array<string, array{?string, ?string}> */
    public static function blankAccounts(): array
    {
        $cases = [];
        foreach (['null' => null, 'empty' => '', 'spaces' => '   '] as $name => $account) {
            $cases[$name] = [$account, null];
            $cases["$name, on a schedule"] = [$account, '700100-009'];
        }

        return $cases;
    }

    private function blankInvoice(?string $account = null, ?string $schedule = null): OrderInvoice
    {
        $invoice = $this->unconsidered();
        DB::table('orders')->where('id', $invoice->order_id)->update(['funding_account' => $account, 'lease_schedule' => $schedule]);

        return $invoice->fresh();
    }

    #[DataProvider('blankAccounts')]
    public function test_an_invoice_with_no_account_cannot_be_newly_approved(?string $account, ?string $schedule): void
    {
        $invoice = $this->blankInvoice($account, $schedule);
        $before = $invoice->getAttributes();
        $teams = $this->spy(TeamsNotifier::class);

        $this->assertRefusedByQueueAndApi($invoice, null, 'Set the account first');
        $this->assertRefusedByQueueAndApi($invoice, '2026-09-12', 'Set the account first');
        $this->assertSame(0, $this->dispatchDue());

        $this->assertEquals($before, $invoice->fresh()->getAttributes());
        $this->assertFalse(app(OkayToPay::class)->coversPurchase($invoice->fresh()));
        $this->assertSame(0, OkayToPayFlowRecord::count());
        $this->assertSame(0, OkayToPayDelivery::count());
        $this->assertSame(0, OkayToPayLegacySettlement::count());
        $teams->shouldNotHaveReceived('send');
        $teams->shouldNotHaveReceived('sendLater');
        Mail::assertNothingSent();
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function stillNeedsAccount(): array
    {
        return [
            'no date' => [['invoice_date' => null], []],
            'on the cutoff' => [['invoice_date' => '2026-09-10'], []],
            'regular, as a form saves it' => [['invoice_type' => 'regular'], []],
            'invalid mode' => [[], ['leasing.purchase_okp_mode' => 'sometimes']],
            'unreadable cutoff' => [['invoice_date' => '2020-01-01'], ['leasing.purchase_okp_invoices_from' => 'soon']],
            'review mode' => [[], ['leasing.purchase_okp_mode' => 'review']],
            'leases off' => [[], ['leasing.okp_mode' => 'off']],
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('stillNeedsAccount')]
    public function test_nothing_unreadable_or_missing_avoids_needing_an_account(array $facts, array $config): void
    {
        $invoice = $this->blankInvoice();
        $this->setRow($invoice, $facts + ['notes' => null]);
        config($config);

        $this->assertRefusedByQueueAndApi($invoice->fresh(), null, 'Set the account first');
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function needsNoAccount(): array
    {
        return [
            'an adjustment' => [['invoice_type' => 'credit'], []],
            'before the cutoff' => [['invoice_date' => '2026-09-09'], []],
            'purchases off' => [[], ['leasing.purchase_okp_mode' => 'off']],
            'no cutoff' => [[], ['leasing.purchase_okp_invoices_from' => '']],
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('needsNoAccount')]
    public function test_an_excluded_invoice_with_no_account_is_approved_and_edited_as_before(array $facts, array $config): void
    {
        foreach (['queue', 'api'] as $route) {
            config(['leasing.purchase_okp_invoices_from' => '2026-09-10']);
            $invoice = $this->unconsidered([], $this->order(['order_number' => 'ORD-'.$route, 'purchase_order_id' => null]), 'INV-'.$route);
            DB::table('orders')->where('id', $invoice->order_id)->update(self::BLANK);
            $this->setRow($invoice, $facts + ['notes' => null]);
            config($config);
            $actor = User::factory()->superuser()->create();

            if ($route === 'queue') {
                $this->actingAs($actor, 'web')
                    ->patch(route('reports.procurement.invoice-approval.update', $invoice->id), ['approval_status' => 'approved'])
                    ->assertSessionHasNoErrors();
            } else {
                $this->actingAsForApi($actor)
                    ->patchJson(route('api.order-invoices.approval', $invoice->id), ['approval_status' => 'approved'])
                    ->assertOk();
            }
            $this->assertSame('approved', $invoice->fresh()->approval_status);

            $invoice->fresh()->update(['total' => 106]);
            $this->assertSame('approved', $invoice->fresh()->approval_status);
        }
    }

    public function test_an_approval_already_given_with_no_account_can_be_resaved_disputed_and_reopened(): void
    {
        $actor = User::factory()->superuser()->create();
        foreach (['approved', 'disputed', 'pending'] as $status) {
            $invoice = $this->unconsidered([], $this->order(['order_number' => 'ORD-'.$status, 'purchase_order_id' => null]), 'INV-'.$status);
            DB::table('orders')->where('id', $invoice->order_id)->update(self::BLANK);
            $this->actingAs($actor, 'web');
            config(['leasing.purchase_okp_mode' => 'off']);
            app(InvoiceApproval::class)->apply($invoice->fresh(), $actor, ['approval_status' => 'approved']);
            config(['leasing.purchase_okp_mode' => 'auto']);

            app(InvoiceApproval::class)->apply($invoice->fresh(), $actor, ['approval_status' => $status, 'notes' => 'Filed']);
            $this->assertSame($status, $invoice->fresh()->approval_status);
            if ($status !== 'approved') {
                $this->assertRefusedByQueueAndApi($invoice->fresh(), null, 'Set the account first');
            }
        }
    }

    public function test_once_its_account_is_set_every_purchase_check_still_applies(): void
    {
        $invoice = $this->blankInvoice();
        $this->assertRefusedByQueueAndApi($invoice, null, 'Set the account first');

        // Set, but not accepted.
        $invoice->order->update(['funding_account' => 'purchase_admin']);
        $this->assertRefusedByQueueAndApi($invoice->fresh());
        $this->assertStringNotContainsString('Set the account first', $this->refusal($invoice->fresh()));

        // Accepted, then its purchase order was closed. It waits for that to be reopened.
        app(OkayToPay::class)->consider($invoice->fresh());
        $this->accept($invoice->fresh());
        $closed = trans('admin/purchase-orders/general.okp_reason_po_not_in_force', ['po' => 'PO-TEST-1']);
        $invoice->fresh()->order->purchaseOrder->update(['status' => 'closed']);
        $this->assertRefusedByQueueAndApi($invoice->fresh(), null, $closed);
        $invoice->fresh()->order->purchaseOrder->update(['status' => 'open']);
        $this->assertSame('', $this->refusal($invoice->fresh()));
        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    public function test_a_lease_still_sends_itself_and_one_with_no_account_never_does(): void
    {
        $blank = $this->accept($this->ingest($this->order(self::AS_LEASE + ['order_number' => 'ORD-BLANK', 'purchase_order_id' => null]), 'INV-BLANK'));
        $lease = $this->accept($this->ingest($this->order(self::AS_LEASE + ['order_number' => 'ORD-LEASE', 'purchase_order_id' => null]), 'INV-LEASE'));
        $this->assertSame([OkayToPay::QUEUED, OkayToPay::QUEUED], [$blank->okp_status, $lease->okp_status]);
        DB::table('orders')->where('id', $blank->order_id)->update(['funding_account' => null]);

        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame(OkayToPay::SENT, $lease->fresh()->okp_status);
        $this->assertNotSame(OkayToPay::SENT, $blank->fresh()->okp_status);
        Mail::assertSentCount(1);
        Mail::assertSent(OkayToPayMail::class, fn (OkayToPayMail $mail) => $mail->hasTo('lessor@lessor.test'));
    }

    public function test_the_account_is_read_under_lock_and_checked_before_other_rules(): void
    {
        $invoice = $this->blankInvoice();
        $stale = $invoice->fresh();
        $stale->setRelation('order', $stale->order->replicate()->forceFill(['funding_account' => 'purchase_admin']));
        $this->assertStringContainsString('Set the account first', $this->refusal($stale));

        OkayToPayFlow::add($invoice->id, 'other-key', OkayToPayFlow::LEASE, 0);
        $this->assertStringContainsString('Set the account first', $this->refusal($invoice->fresh()));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function leftAlone(): array
    {
        return [
            'sent' => [['okp_status' => 'sent', 'okp_sent_at' => '2026-09-15 10:00:00']],
            'sent date only' => [['okp_sent_at' => '2026-09-15 10:00:00']],
            'paid by AP' => [['ap_status' => 'paid']],
            'scheduled by AP' => [['ap_status' => 'scheduled']],
        ];
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('leftAlone')]
    public function test_bringing_in_a_sent_or_settled_invoice_leaves_its_approval(array $facts): void
    {
        $invoice = $this->approvedOutside(['funding_account' => 'purchase_curriculum']);
        $this->setRow($invoice, $facts);
        $invoice->fresh()->order->update(['funding_account' => 'purchase_admin']);

        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    public function test_a_lease_that_stays_a_lease_keeps_its_approval_through_any_edits(): void
    {
        $invoice = $this->approvedOutside(self::AS_LEASE);
        DB::transaction(function () use ($invoice) {
            $invoice->fresh()->update(['invoice_date' => '2026-09-20', 'total' => 106]);
            $invoice->fresh()->order->update(['lease_schedule' => '700100-010', 'funding_account' => 'lease_curriculum']);
        });

        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    private function changePurchaseOrderFact(OrderInvoice $invoice, string $how): void
    {
        $order = $invoice->order;
        $po = OkayToPayFlow::purchaseOrderFor($invoice);
        $other = fn () => PurchaseOrder::factory()->create(['supplier_id' => $order->supplier_id]);
        $line = $invoice->items()->first();
        match ($how) {
            'order PO' => $order->update(['purchase_order_id' => $other()->id]),
            'order PO, quietly' => $order->forceFill(['purchase_order_id' => $other()->id])->saveQuietly(),
            'order PO removed' => $order->update(['purchase_order_id' => null]),
            'invoice PO' => $invoice->update(['purchase_order_id' => $other()->id]),
            'PO number' => $po->update(['po_number' => 'PO-CHANGED']),
            'PO supplier' => $po->update(['supplier_id' => Supplier::factory()->create()->id]),
            'PO closed' => $po->update(['status' => 'closed']),
            'PO amended' => $po->update(['status' => 'amended']),
            'PO deleted' => $po->delete(),
            'line PO' => $line->update(['purchase_order_id' => $other()->id]),
            'line PO, quietly' => $line->forceFill(['purchase_order_id' => $other()->id])->saveQuietly(),
            'line cost' => $line->update(['unit_cost' => 90]),
            'line quantity' => $line->update(['quantity' => 2]),
            'line description' => $line->update(['description' => 'Something else']),
            'line device' => $line->update(['item_id' => Asset::factory()->create()->id]),
            'line moved off the invoice' => $line->update(['invoice_id' => null]),
            'line added' => $line->replicate()->fill(['description' => 'Extra'])->save(),
            'line deleted' => $line->delete(),
            'invoice total' => $invoice->update(['total' => 106]),
            'invoice tax' => $invoice->update(['tax_gst' => 6]),
            'quote total' => $order->update(['quote_total' => 9000]),
            'quote unconfirmed' => $order->update(['quote_confirmed_at' => null]),
            'quote number' => $order->update(['quote_number' => 'Q-CHANGED']),
            'order number' => $order->update(['order_number' => 'ORD-CHANGED']),
            'order company' => $order->update(['company_id' => Company::factory()->create()->id]),
            'order cancelled' => $order->update(['status' => 'cancelled']),
        };
    }

    /** @return array<string, array{string}> */
    public static function purchaseOrderFacts(): array
    {
        $facts = ['order PO', 'order PO, quietly', 'order PO removed', 'invoice PO', 'PO number', 'PO supplier', 'PO closed',
            'PO amended', 'PO deleted', 'line PO', 'line PO, quietly', 'line cost', 'line quantity', 'line description',
            'line device', 'line moved off the invoice', 'line added', 'line deleted', 'invoice total', 'invoice tax',
            'quote total', 'quote unconfirmed', 'quote number', 'order number', 'order company', 'order cancelled'];

        return array_combine($facts, array_map(fn ($fact) => [$fact], $facts));
    }

    #[DataProvider('purchaseOrderFacts')]
    public function test_changing_a_checked_fact_takes_the_approval_back(string $how): void
    {
        $invoice = $this->approvedAndUnsent();
        $this->changePurchaseOrderFact($invoice, $how);

        $this->assertReopened($invoice);
        $this->assertSame(OkayToPay::HELD, $invoice->fresh()->okp_status);
        $this->assertNotNull(app(OkayToPayAcceptance::class)->latest($invoice));
        $this->assertSame(1, OkayToPayFlowRecord::where('invoice_id', $invoice->id)->where('flow', OkayToPayFlow::PURCHASE)->count());
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingSent();
    }

    /** Approved and waiting, on a purchase order of its own. */
    private function approvedOnItsOwnPurchaseOrder(): OrderInvoice
    {
        config(['leasing.purchase_okp_mode' => 'review']);
        $order = $this->order();
        $invoice = $this->ingest($order);
        $invoice->update(['purchase_order_id' => PurchaseOrder::factory()->create(['po_number' => 'PO-OWN', 'supplier_id' => $order->supplier_id])->id]);
        $invoice = $this->accept($invoice->refresh());
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);

        return $invoice->refresh();
    }

    public function test_an_orders_purchase_order_is_not_a_fact_of_an_invoice_with_its_own(): void
    {
        $invoice = $this->approvedOnItsOwnPurchaseOrder();
        $orders = $invoice->order->purchaseOrder;
        $orders->update(['po_number' => 'PO-CHANGED', 'status' => 'closed']);
        $invoice->order->update(['purchase_order_id' => PurchaseOrder::factory()->create()->id]);
        $orders->delete();
        $this->assertSame('approved', $invoice->fresh()->approval_status);

        $invoice->fresh()->purchaseOrder->update(['status' => 'closed']);
        $this->assertReopened($invoice);
    }

    /** @return array<string, array{string}> */
    public static function purchaseOrderPaths(): array
    {
        $paths = ['order form', 'PO form', 'relink API', 'relink API, only its own PO', 're-post', 'bulk PO delete'];

        return array_combine($paths, array_map(fn ($path) => [$path], $paths));
    }

    #[DataProvider('purchaseOrderPaths')]
    public function test_every_way_to_change_a_purchase_order_takes_the_approval_back(string $path): void
    {
        $own = $path === 'relink API, only its own PO';
        $invoice = $own ? $this->approvedOnItsOwnPurchaseOrder() : $this->approvedAndUnsent();
        $order = $invoice->order;
        $po = $order->purchaseOrder;
        $other = PurchaseOrder::factory()->create(['po_number' => 'PO-OTHER', 'supplier_id' => $order->supplier_id]);
        $actor = User::factory()->superuser()->create();
        $fields = ['po_number' => 'PO-CHANGED', 'status' => 'open', 'supplier_id' => $po->supplier_id, 'fiscal_year' => $po->fiscal_year];

        match ($path) {
            'order form' => $this->actingAs($actor, 'web')->put(route('orders.update', $order->id), [
                'order_number' => $order->order_number, 'supplier_id' => $order->supplier_id, 'company_id' => $order->company_id,
                'purchase_order_id' => $other->id,
            ]),
            'PO form' => $this->actingAs($actor, 'web')->put(route('purchase-orders.update', $po->id), $fields),
            // With its own PO, only the bulk update of invoices changes it.
            'relink API', 'relink API, only its own PO' => $this->actingAsForApi($actor)
                ->patchJson(route('api.orders.purchase-order', $order->id), ['purchase_order_id' => $own ? $po->id : $other->id])->assertOk(),
            're-post' => $this->actingAsForApi($actor)->postJson(route('api.orders.ingest'), [
                'order_number' => $order->order_number, 'purchase_order_number' => 'PO-OTHER',
                'invoice' => ['invoice_number' => 'INV-BUY-1', 'invoice_date' => '2026-09-10', 'subtotal' => 100,
                    'tax_gst' => 5, 'tax_pst' => 0, 'shipping' => 0, 'total' => 105],
                'items' => [['asset_id' => $invoice->items()->first()->item_id, 'description' => 'Test laptop',
                    'quantity' => 1, 'unit_cost' => 100, 'warranty_cost' => 0]],
            ])->assertOk(),
            'bulk PO delete' => $this->actingAs($actor, 'web')->post(route('purchase-orders.bulk.delete'), ['ids' => [$po->id]]),
        };

        $this->assertReopened($invoice);
        $this->assertSame(0, $this->dispatchDue());
        Mail::assertNothingSent();
    }

    #[DataProvider('purchaseOrderFacts')]
    public function test_changing_a_fact_on_an_approved_lease_leaves_the_approval(string $how): void
    {
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        $this->changePurchaseOrderFact($invoice->refresh(), $how);

        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    public function test_receiving_and_unchanged_saves_leave_the_approval(): void
    {
        $invoice = $this->approvedAndUnsent();
        $order = $invoice->order;
        $invoice->items()->first()->update(['received_at' => now()]);
        $order->refresh()->recalculateStatus();
        $this->assertSame('received', $order->fresh()->status);
        $order->purchaseOrder->update(['title' => 'Another title', 'notes' => 'Filed']);
        // The vendor feed clears a line's PO, which still means the invoice's.
        $invoice->items()->first()->update(['purchase_order_id' => $order->purchase_order_id]);
        $invoice->items()->first()->update(['purchase_order_id' => null]);

        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    /** @return array<string, array{string}> */
    public static function editPaths(): array
    {
        return array_map(fn ($path) => [$path], [
            'invoice form' => 'invoice form', 'order form' => 'order form', 'vendor response API' => 'vendor response API',
            'send to vendor API' => 'send to vendor API', 'send to vendor form' => 'send to vendor form', 're-post' => 're-post',
        ]);
    }

    #[DataProvider('editPaths')]
    public function test_every_way_to_edit_takes_the_approval_back(string $path): void
    {
        $invoice = $this->approvedAndUnsent();
        $order = $invoice->order;
        $actor = User::factory()->superuser()->create();

        match ($path) {
            'invoice form' => $this->actingAs($actor, 'web')->put(route('orders.invoices.update', [$order->id, $invoice->id]), [
                'invoice_number' => $invoice->invoice_number, 'invoice_date' => '2026-09-20',
                'subtotal' => 100, 'tax_gst' => 5, 'tax_pst' => 0, 'shipping' => 0, 'total' => 105,
            ]),
            'order form' => $this->actingAs($actor, 'web')->put(route('orders.update', $order->id), [
                'order_number' => $order->order_number, 'supplier_id' => Supplier::factory()->create()->id,
                'purchase_order_id' => $order->purchase_order_id,
            ]),
            'vendor response API' => $this->actingAsForApi($actor)->postJson(route('api.orders.vendor-response', $order->id), [
                'step' => 'sent', 'funding_account' => 'purchase_curriculum',
            ])->assertOk(),
            'send to vendor API' => $this->actingAsForApi($actor)->postJson(route('api.orders.send-vendor', $order->id), [
                'lease_schedule' => '700100-009', 'test' => true,
            ]),
            'send to vendor form' => $this->actingAs($actor, 'web')->post(route('orders.send-vendor', $order->id), [
                'lease_schedule' => '700100-009', 'test' => true,
            ]),
            're-post' => $this->ingest($order, date: '2026-09-20', asset: $invoice->items()->first()->item),
        };

        $this->assertReopened($invoice);
        $this->assertSame(0, $this->dispatchDue());
    }

    public function test_an_edit_from_a_copy_loaded_before_the_approval_still_takes_it_back(): void
    {
        config(['leasing.purchase_okp_mode' => 'review']);
        $invoice = $this->accept($this->ingest($this->order()));
        $stale = $invoice->fresh();
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);

        $stale->update(['invoice_date' => '2026-09-20']);
        $this->assertReopened($invoice);
        $this->assertSame('pending', $stale->approval_status);
    }

    public function test_the_edit_and_taking_the_approval_back_happen_together_or_not_at_all(): void
    {
        $invoice = $this->approvedAndUnsent();
        $order = $invoice->order;
        Actionlog::creating(fn () => throw new \RuntimeException('Could not take the approval back'));

        try {
            $order->update(['funding_account' => null]);
            $this->fail('The edit must not be kept without taking the approval back');
        } catch (\RuntimeException) {
            $this->assertSame('purchase_admin', DB::table('orders')->where('id', $order->id)->value('funding_account'));
            $this->assertSame('approved', $invoice->fresh()->approval_status);
        } finally {
            Event::forget('eloquent.creating: '.Actionlog::class);
        }
    }

    public function test_edits_that_change_nothing_or_come_too_late_leave_the_approval(): void
    {
        $invoice = $this->approvedAndUnsent();
        $asset = $invoice->items()->first()->item;
        $this->setRow($invoice, ['invoice_type' => 'regular']);
        // The vendor feed says "standard" for what a form saves as "regular".
        $this->ingest($invoice->order, asset: $asset);
        $invoice->refresh()->update(['notes' => 'Filed']);
        $invoice->order->refresh()->update(['notes' => 'Filed']);
        $this->assertSame('approved', $invoice->fresh()->approval_status);

        foreach ([['ap_status' => 'paid'], ['okp_status' => 'sent', 'okp_sent_at' => now()]] as $i => $facts) {
            $this->setRow($invoice, ['ap_status' => null, ...$facts]);
            $invoice->fresh()->order->update(['funding_account' => $i ? 'purchase_admin' : 'purchase_curriculum']);
            $this->assertSame('approved', $invoice->fresh()->approval_status);
        }
    }

    public function test_edits_while_purchases_are_off_leave_the_approval(): void
    {
        $invoice = $this->approvedAndUnsent();
        config(['leasing.purchase_okp_mode' => 'off']);
        $invoice->order->update(['funding_account' => null]);
        $invoice->refresh()->update(['invoice_date' => '2026-09-20']);

        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    public function test_editing_an_approved_lease_leaves_the_approval(): void
    {
        $invoice = $this->accept($this->ingest($this->order(self::AS_LEASE)));
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
        $invoice->refresh()->order->update(['lease_schedule' => '700100-010']);
        $invoice->refresh()->update(['invoice_date' => '2026-09-20']);

        $this->assertSame('approved', $invoice->fresh()->approval_status);
    }

    /** @return array<string, array{string, string, bool, bool}> */
    public static function replacements(): array
    {
        $cases = [];
        foreach (['number', 'supplier', 'number then supplier'] as $edit) {
            foreach (['original', 'replacement'] as $claimed) {
                foreach ([false, true] as $handled) {
                    foreach ([false, true] as $deleted) {
                        $cases["$edit changed, $claimed claimed, ".($handled ? 'with' : 'no').' record'.($deleted ? ', row deleted' : '')]
                            = [$edit, $claimed, $handled, $deleted];
                    }
                }
            }
        }

        return $cases;
    }

    /** An invoice that has moved on from its first vendor and number, and one that now has them. */
    private function replaced(string $edit, bool $handled): array
    {
        $order = $this->order();
        $supplierId = $order->supplier_id;
        $original = $handled ? $this->ingest($order) : $this->unconsidered(order: $order);
        if ($edit !== 'supplier') {
            $original->update(['invoice_number' => 'INV-MOVED']);
        }
        if ($edit !== 'number') {
            $order->refresh()->update(['supplier_id' => Supplier::factory()->create()->id]);
            DB::table('purchase_orders')->where('id', $order->purchase_order_id)->update(['supplier_id' => $order->supplier_id]);
        }

        config(['leasing.purchase_okp_mode' => 'off']);
        $next = $this->order(['order_number' => 'ORD-NEXT', 'supplier_id' => $supplierId]);
        $this->ingest($next, asset: Asset::factory()->create());
        // By its order, because the original can have the same number.
        $replacement = OrderInvoice::where('order_id', $next->id)->firstOrFail();
        $this->assertNotSame($original->id, $replacement->id);
        config(['leasing.purchase_okp_mode' => 'auto']);

        return ['original' => $original->refresh(), 'replacement' => $replacement];
    }

    #[DataProvider('replacements')]
    public function test_only_one_of_an_invoice_and_its_replacement_can_be_claimed(string $edit, string $claimed, bool $handled, bool $deleted): void
    {
        $rows = $this->replaced($edit, $handled);
        $first = $rows[$claimed];
        $second = $rows[$claimed === 'original' ? 'replacement' : 'original'];

        $first = $this->accept($first);
        $this->travel(1)->seconds();
        $this->assertTrue(app(OkayToPay::class)->send($first));
        if ($deleted) {
            $first->fresh()->delete();
        }
        Mail::fake();

        $this->assertRefusedByQueueAndApi($second->fresh(), null, 'already been reserved');
        try {
            $this->accept($second->fresh());
            $this->fail('The other one must not gain acceptance');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already been reserved', implode(' ', $e->errors()['decision']));
        }
        $this->assertFalse(app(OkayToPay::class)->send($second->fresh()));
        Mail::assertNothingSent();
    }

    public function test_claims_are_found_through_any_number_of_old_identities(): void
    {
        $invoice = $this->unconsidered();
        $supplierId = $invoice->order->supplier_id;
        $key = fn (string $number) => OkayToPayHistory::identityKey($supplierId, $number);
        // This one was once A. Another was A, then B. A third was B, and was claimed as C.
        foreach ([[$invoice->id, 'A'], [900001, 'A'], [900001, 'B'], [900002, 'B'], [900002, 'C']] as [$id, $number]) {
            DB::table('okay_to_pay_identities')->insertOrIgnore(['invoice_id' => $id, 'invoice_key' => $key($number), 'created_at' => now()]);
        }
        $this->claim(900003, $key('C'));

        $this->assertCount(1, OkayToPayFlow::claims($invoice));
    }

    public function test_a_lease_handled_under_a_changed_number_blocks_its_replacement_as_a_purchase(): void
    {
        config(['leasing.okp_mode' => 'off']);
        $order = $this->order(self::AS_LEASE);
        $lease = $this->ingest($order);
        $this->assertNull($lease->okp_status);
        $lease->update(['invoice_number' => 'INV-MOVED']);
        config(['leasing.okp_mode' => 'auto']);
        app(OkayToPay::class)->consider($lease->refresh());

        $this->assertApprovalRefused(OrderInvoice::factory()->create([
            'order_id' => $this->order(['order_number' => 'ORD-NEXT', 'supplier_id' => $order->supplier_id])->id,
            'invoice_number' => 'INV-BUY-1', 'invoice_date' => '2026-09-10', 'approval_status' => 'pending', 'okp_status' => null,
        ]));
    }

    public function test_an_ordinary_approval_under_a_changed_number_blocks_its_replacement(): void
    {
        $rows = $this->replaced('number', false);
        config(['leasing.purchase_okp_mode' => 'off']);
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor, 'web');
        app(InvoiceApproval::class)->apply($rows['original'], $actor, ['approval_status' => 'approved']);
        config(['leasing.purchase_okp_mode' => 'auto']);

        $this->assertRefusedByQueueAndApi($rows['replacement']->fresh(), null, 'historical approval');
    }

    public function test_every_claim_waits_for_the_one_claim_lock_before_anything_shared(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Only MySQL shows the locking reads in its SQL.');
        }

        foreach ([['INV-A', self::AS_PURCHASE], ['INV-B', self::AS_LEASE]] as [$number, $facts]) {
            $invoice = $this->ingest($this->order($facts + ['order_number' => 'ORD-'.$number]), $number);
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(OkayToPayAcceptance::class)->lockFacts($invoice->fresh());
            $locks = collect(DB::getQueryLog())->pluck('query')->skip(1)->values();
            DB::disableQueryLog();

            $at = fn (string $table) => $locks->search(fn ($sql) => str_contains($sql, "from `$table`") && str_contains($sql, 'for update'));
            $this->assertNotFalse($at('okay_to_pay_locks'));
            $this->assertLessThan($at('suppliers'), $at('okay_to_pay_locks'));
            $this->assertLessThan($locks->search(fn ($sql) => ! str_contains($sql, 'for update')), $at('okay_to_pay_locks'));
        }

        // It really is held: another connection cannot take it.
        config(['database.connections.okp_second' => config('database.connections.mysql')]);
        try {
            DB::connection('okp_second')->transaction(fn () => DB::connection('okp_second')
                ->select("select * from okay_to_pay_locks where name = 'claims' for update nowait"));
            $this->fail('A second connection took the claim lock');
        } catch (QueryException $e) {
            $this->assertStringContainsString('NOWAIT', $e->getMessage());
        } finally {
            DB::purge('okp_second');
        }
    }

    public function test_without_its_lock_row_nothing_is_claimed(): void
    {
        $invoice = $this->accept($this->ingest($this->order()));
        DB::table('okay_to_pay_locks')->delete();

        try {
            app(OkayToPay::class)->send($invoice);
            $this->fail('A claim needs its lock');
        } catch (\RuntimeException) {
            $this->assertSame(0, OkayToPayDelivery::count());
        }
        Mail::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function policyCases(): array
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../../fixtures/okay-to-pay-policy.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_combine($fixture['purchase_scenarios'], array_map(fn ($case) => [$case], $fixture['purchase_scenarios']));
    }

    #[DataProvider('policyCases')]
    public function test_the_shared_purchase_policy_guards_actual_sending(string $scenario): void
    {
        $order = $this->order();
        $invoice = $this->ingest($order);
        $evidence = app(OkayToPayAcceptance::class);
        if ($scenario !== 'missing') {
            $this->accept($invoice);
        }

        match ($scenario) {
            'missing', 'current' => null,
            'stale_purchase_order' => $order->purchaseOrder->update(['po_number' => 'PO-CHANGED']),
            'missing_purchase_order' => $order->update(['purchase_order_id' => null]),
            'stale_serial' => $invoice->items()->first()->item->update(['serial' => 'SERIAL-CHANGED']),
            'revoked' => $evidence->record($invoice, User::factory()->superuser()->create(), [
                'decision' => 'revoke', 'fingerprint' => $evidence->fingerprint($invoice),
                'expected_acceptance_id' => $evidence->latest($invoice)->id,
            ]),
            'cancelled' => $order->update(['status' => 'cancelled']),
            'financial_mismatch' => $invoice->update(['total' => 1]),
            'quote_unconfirmed' => $order->update(['quote_confirmed_at' => null]),
            'lease_schedule_added' => $order->update(['lease_schedule' => '700100-009']),
            'funding_cleared' => $order->update(['funding_account' => null]),
            'adjustment' => $invoice->update(['invoice_type' => 'credit']),
            'before_cutoff' => config(['leasing.purchase_okp_invoices_from' => '2026-09-11']),
            'accounts_payable_settled' => $invoice->forceFill(['ap_status' => 'paid'])->save(),
            'leased_asset' => $invoice->items()->first()->item->update(['lease_contract_id' => '700100-009']),
            'handled_as_lease' => DB::table('okay_to_pay_flows')->update(['flow' => OkayToPayFlow::LEASE]),
            'accounts_payable_entered' => $this->setRow($invoice, ['ap_status' => 'entered']),
            'accounts_payable_on_hold' => $this->setRow($invoice, ['ap_status' => 'on_hold']),
            'accounts_payable_unknown_status' => $this->setRow($invoice, ['ap_status' => 'something_else']),
            'accounts_payable_voucher_only' => $this->setRow($invoice, ['ap_voucher_number' => 'V-1']),
            'accounts_payable_payment_reference' => $this->setRow($invoice, ['ap_payment_reference' => 'R-1']),
            'accounts_payable_entered_with_method' => $this->setRow($invoice, ['ap_status' => 'entered', 'ap_payment_method' => 'EFT']),
            'accounts_payable_zero_amount' => $this->setRow($invoice, ['ap_voucher_number' => 'V-1', 'ap_paid_amount' => 0]),
            'accounts_payable_payment_method' => $this->setRow($invoice, ['ap_payment_method' => 'EFT']),
            'accounts_payable_scheduled' => $this->setRow($invoice, ['ap_status' => 'scheduled']),
            'accounts_payable_voided' => $this->setRow($invoice, ['ap_status' => 'voided']),
            'accounts_payable_partially_paid' => $this->setRow($invoice, ['ap_status' => 'partially_paid', 'ap_paid_amount' => 1]),
            'claimed_on_another_row' => $this->claimElsewhere($invoice, 'row'),
            'invalid_setting' => config(['leasing.purchase_okp_mode' => 'Auto']),
            'accounts_payable_conflicting' => $this->setRow($invoice, ['ap_status' => 'voided', 'ap_paid_at' => '2026-09-12']),
            'purchase_order_closed' => $this->breakPurchaseOrder($invoice, 'closed'),
            'purchase_order_blank_status' => $this->breakPurchaseOrder($invoice, 'blank status'),
            'purchase_order_unknown_status' => $this->breakPurchaseOrder($invoice, 'unknown status'),
            'purchase_order_cancelled' => $this->breakPurchaseOrder($invoice, 'cancelled'),
            'purchase_order_no_supplier' => $this->breakPurchaseOrder($invoice, 'no supplier'),
            'purchase_order_other_supplier' => $this->breakPurchaseOrder($invoice, 'other supplier'),
            'line_on_other_purchase_order' => $this->breakPurchaseOrder($invoice, 'line on another'),
            'external_recipient' => config(['leasing.purchase_okp_to' => 'someone@outside.test']),
            'lessor_recipient' => config(['leasing.purchase_okp_cc' => 'lessor@lessor.test']),
            'no_recipient' => config(['leasing.purchase_okp_to' => '']),
            'disputed' => null,
            'unknown_delivery' => $this->failTransport(),
        };

        $invoice->refresh()->update(['approval_status' => $scenario === 'disputed' ? 'disputed' : 'approved']);
        $fixture = json_decode(file_get_contents(__DIR__.'/../../fixtures/okay-to-pay-policy.json'), true, flags: JSON_THROW_ON_ERROR);
        $sends = in_array($scenario, $fixture['purchase_scenarios_that_send'], true);
        $this->assertSame($sends, app(OkayToPay::class)->send($invoice));

        if ($scenario === 'unknown_delivery') {
            $this->assertSame(OkayToPay::UNCERTAIN, $invoice->refresh()->okp_status);
            Mail::fake();
            $this->assertFalse(app(OkayToPay::class)->send($invoice));
        }

        if ($sends) {
            $this->assertFalse(app(OkayToPay::class)->send($invoice));
            Mail::assertSentCount(1);
        } else {
            Mail::assertNothingSent();
        }
    }

    private function failTransport(): void
    {
        Mail::swap(new MailManager($this->app));
        $transport = \Mockery::mock(TransportInterface::class);
        $transport->shouldReceive('send')->once()->andThrow(new \RuntimeException('Connection lost after handoff'));
        Mail::mailer()->setSymfonyTransport($transport);
    }
}
