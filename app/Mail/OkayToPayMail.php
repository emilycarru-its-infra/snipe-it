<?php

namespace App\Mail;

use App\Models\Asset;
use App\Models\OrderInvoice;
use App\Services\Leasing\OkayToPay;
use App\Services\Leasing\OkayToPayFlow;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Our "OK to pay" for one vendor invoice, to whoever pays it: the lessor for
 * one on a lease schedule, before its approval letter has to ask, or our own
 * accounts payable for a purchase, named by purchase order. Lists what was
 * billed so it can be matched to the invoice they hold, and attaches the same
 * lines as a CSV for their own reconciliation.
 * OkayToPay decides when it goes and addresses it.
 */
class OkayToPayMail extends BaseMailable
{
    use Queueable, SerializesModels;

    public OrderInvoice $invoice;

    protected OkayToPayFlow $flow;

    public function __construct(OrderInvoice $invoice, public readonly bool $sample = false, ?OkayToPayFlow $flow = null)
    {
        $this->invoice = $invoice->loadMissing(['order.supplier', 'items.item']);
        $this->flow = $flow ?? OkayToPayFlow::for($this->invoice);
    }

    protected ?string $frozenHtml = null;

    protected ?Envelope $frozenEnvelope = null;

    protected ?string $frozenCsv = null;

    public function freeze(): array
    {
        $this->frozenEnvelope = $this->envelope();
        $this->frozenCsv = $this->csv();
        $this->frozenHtml = $this->render();

        return [
            'subject' => $this->frozenEnvelope->subject,
            'from' => $this->frozenEnvelope->from->address,
            'from_name' => $this->frozenEnvelope->from->name,
            'html' => $this->frozenHtml,
            'csv' => $this->frozenCsv,
        ];
    }

    public function envelope(): Envelope
    {
        if ($this->frozenEnvelope) {
            return $this->frozenEnvelope;
        }
        $from = $this->fromAddress();

        return new Envelope(
            from: $from,
            replyTo: [$from],
            subject: ($this->sample ? trans('admin/purchase-orders/general.okp_test_prefix').' ' : '').$this->overriddenSubject($this->flow->key, trans($this->flow->forPurchases() ? 'mail.okay_to_pay_purchase_subject' : 'mail.okay_to_pay_subject', $this->subjectVars())),
        );
    }

    public function content(): Content
    {
        if ($this->frozenHtml !== null) {
            return new Content(htmlString: $this->frozenHtml);
        }
        $data = $this->viewData();

        return $this->sample
            ? new Content(markdown: 'notifications.markdown.okay-to-pay', with: $data)
            : $this->bodyContent($this->flow->key, 'notifications.markdown.okay-to-pay', $data);
    }

    protected function viewData(): array
    {
        $order = $this->invoice->order;

        $data = [
            'sample' => $this->sample,
            'invoice' => $this->invoice,
            'order' => $order,
            'supplier' => $order?->supplier,
            'schedule' => $order?->lease_schedule,
            'purchase' => $this->flow->forPurchases(),
            'purchase_order' => $this->purchaseOrderNumber(),
            'lines' => $this->lines(),
            'amounts' => [
                'subtotal' => OkayToPay::money($this->invoice->subtotal),
                'gst' => OkayToPay::money($this->invoice->tax_gst),
                'pst' => OkayToPay::money($this->invoice->tax_pst),
                'shipping' => OkayToPay::money($this->invoice->shipping),
                'total' => OkayToPay::money($this->invoice->total),
            ],
            'signature' => $this->fromAddress()->name ?: $this->fromAddress()->address,
        ];

        return $this->clean($data);
    }

    /**
     * A purchase email's data with every value made safe for Markdown. A
     * lease email's is left as it is.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function clean(array $data): array
    {
        return $this->flow->forPurchases() ? CleanEmailValue::data($data) : $data;
    }

    /**
     * Laravel adds this class's public properties to a view after the data it
     * was given, so without this a view would get the records as they are.
     *
     * @return array<string, mixed>
     */
    public function buildViewData()
    {
        $data = parent::buildViewData();

        return array_merge($data, $this->clean(array_intersect_key($data, ['invoice' => true, 'invoices' => true])));
    }

    /**
     * The same for plain text that is not read as Markdown.
     *
     * @template T
     *
     * @param  T  $value
     * @return T|string
     */
    protected function cleanLine(mixed $value): mixed
    {
        return $this->flow->forPurchases() ? CleanEmailValue::line($value) : $value;
    }

    /**
     * @return array<int, mixed>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->csv(), 'ok-to-pay-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $this->invoice->invoice_number).'.csv')
                ->withMime('text/csv'),
        ];
    }

    /**
     * The billed lines as one row each, with the invoice, order and schedule
     * (the purchase order, on a purchase)
     * repeated on every row so the file stands on its own once it is imported.
     */
    public function csv(): string
    {
        if ($this->frozenCsv !== null) {
            return $this->frozenCsv;
        }
        $order = $this->invoice->order;
        $out = fopen('php://temp', 'r+');

        fputcsv($out, [
            'Invoice', 'Invoice Date', 'Vendor', $this->flow->forPurchases() ? 'Purchase Order' : 'Equipment Schedule', 'Order',
            'Asset Tag', 'Serial', 'Manufacturer', 'Model', 'Model Number', 'Description',
            'Quantity', 'Unit Cost', 'Soft Cost', 'Line Total',
        ], escape: '');

        foreach ($this->invoice->items as $line) {
            $asset = $line->item instanceof Asset ? $line->item : null;

            fputcsv($out, [
                self::cell($this->invoice->invoice_number),
                optional($this->invoice->invoice_date)->toDateString(),
                self::cell($order?->supplier?->name),
                self::cell($this->flow->forPurchases() ? $this->purchaseOrderNumber() : $order?->lease_schedule),
                self::cell($order?->order_number),
                self::cell($asset?->asset_tag),
                self::cell($asset?->serial),
                self::cell($asset?->model?->manufacturer?->name),
                self::cell($asset?->model?->name),
                self::cell($asset?->model?->model_number),
                self::cell($line->description ?: ($line->item->name ?? '')),
                (int) $line->quantity,
                number_format((float) $line->unit_cost, 2, '.', ''),
                number_format((float) $line->warranty_cost, 2, '.', ''),
                number_format($line->lineTotal(), 2, '.', ''),
            ], escape: '');
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * One row per billed line, with the serial where the line is a device.
     *
     * @return array<int, array{description: string, quantity: int, serial: ?string, amount: string}>
     */
    private function lines(): array
    {
        return $this->invoice->items->map(fn ($line) => [
            'description' => (string) ($line->description ?: ($line->item->name ?? '')),
            'quantity' => (int) $line->quantity,
            'serial' => $line->item instanceof Asset ? $line->item->serial : null,
            'amount' => OkayToPay::money($line->lineTotal()),
        ])->values()->all();
    }

    /**
     * A text cell that a spreadsheet will not read as a formula. The lines
     * come from the vendor's invoice and someone else opens the file, so
     * a description starting with "=" must stay text on their side.
     */
    private static function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /** Null on a lease, where the schedule is the reference instead. */
    protected function purchaseOrderNumber(): ?string
    {
        return $this->flow->forPurchases() ? OkayToPayFlow::purchaseOrderFor($this->invoice)?->po_number : null;
    }

    /** @return array<string, string> */
    private function subjectVars(): array
    {
        $order = $this->invoice->order;

        return array_map($this->cleanLine(...), [
            'supplier' => $order->supplier->name ?? '',
            'invoice' => $this->invoice->invoice_number,
            'schedule' => (string) ($order->lease_schedule ?? ''),
            'purchase_order' => (string) $this->purchaseOrderNumber(),
            'total' => OkayToPay::money($this->invoice->total),
        ]);
    }

    /**
     * Whoever pays knows its approver by name, so this can come from a person
     * rather than the app's service address; unset, it falls back to that.
     */
    protected function fromAddress(): Address
    {
        $address = (string) $this->flow->setting('from_address');

        return filled($address)
            ? new Address($address, (string) $this->flow->setting('from_name') ?: null)
            : new Address(config('mail.from.address'), config('mail.from.name'));
    }
}
