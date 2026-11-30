<?php

namespace App\Mail;

use App\Models\Asset;
use App\Models\DisposalRun;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to Receiving once a recycling or donation pickup has a date: when it
 * is, who is collecting, how many of each model are going and where they
 * wait. The same heads-up as a lease return pickup.
 */
class DisposalRunReceivingMail extends BaseMailable
{
    use Queueable, SerializesModels;

    public const KEY = 'request.disposal_run_receiving';

    /**
     * What the email log links this email to. No body uses it, so its text
     * never reaches one.
     *
     * @var array<int, Model>
     */
    public array $linkedRecords;

    // The run and sender are not public: a public property is handed to the
    // view as it is, in place of the plain-text values below.
    public function __construct(protected DisposalRun $run, protected ?User $sender = null, public bool $updated = false)
    {
        $this->run->loadMissing(['assets.model.manufacturer', 'assets.location', 'assets.defaultLoc']);
        $this->linkedRecords = array_values(array_filter([$this->run, $this->sender, ...$this->run->assets->all()]));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), config('mail.from.name')),
            replyTo: filled(config('leasing.pickup_request_reply_to')) ? [new Address(config('leasing.pickup_request_reply_to'))] : [],
            subject: $this->overriddenSubject(self::KEY, trans($this->updated ? 'mail.disposal_receiving_subject_updated' : 'mail.disposal_receiving_subject', [
                'date' => $this->run->scheduled_date?->format('D M j'),
                'count' => $this->run->assets->count(),
            ])),
        );
    }

    public function content(): Content
    {
        $assets = $this->run->assets;
        $counts = fn (callable $label) => $assets
            ->groupBy(fn (Asset $asset) => self::plainText($label($asset)) ?: '—')
            ->map->count()->sortKeys()->all();

        // Both the built-in body and a custom one are Markdown, so every
        // value is plain text before either sees it.
        return $this->bodyContent(self::KEY, 'notifications.markdown.disposal-run-receiving', [
            'run' => [
                'id' => $this->run->id,
                'collector' => self::plainText($this->run->collector),
                'reference' => self::plainText($this->run->reference),
                'scheduled_date' => $this->run->scheduled_date?->toDateString(),
                'scheduled_window' => self::plainText($this->run->scheduled_window),
            ],
            'assets' => $assets->map(fn (Asset $asset) => [
                'asset_tag' => self::plainText($asset->asset_tag),
                'serial' => self::plainText($asset->serial),
            ])->values()->all(),
            'count' => $assets->count(),
            'sender' => ['full_name' => self::plainText($this->sender?->full_name ?: $this->sender?->email)],
            'updated' => $this->updated,
            'when' => trim(($this->run->scheduled_date?->format('l, F j, Y') ?? '').', '.(self::plainText($this->run->scheduled_window) ?: trans('mail.lease_pickup_receiving_tbc')), ', '),
            'locations' => $counts(fn (Asset $asset) => $asset->location?->name ?: $asset->defaultLoc?->name),
            // Receiving counts boxes, not serials: one line per model.
            'models' => $counts(fn (Asset $asset) => ($asset->model->manufacturer->name ?? '').' '.($asset->model->name ?? '')),
        ]);
    }
}
