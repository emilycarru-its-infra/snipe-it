<?php

namespace App\Mail;

use App\Models\Asset;
use App\Models\DisposalRun;
use App\Models\User;
use Illuminate\Bus\Queueable;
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

    public function __construct(public DisposalRun $run, public ?User $sender = null, public bool $updated = false)
    {
        $this->run->loadMissing(['assets.model.manufacturer', 'assets.location', 'assets.defaultLoc']);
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

        return $this->bodyContent(self::KEY, 'notifications.markdown.disposal-run-receiving', [
            'run' => $this->run,
            'assets' => $assets,
            'sender' => $this->sender,
            'updated' => $this->updated,
            'when' => trim(($this->run->scheduled_date?->format('l, F j, Y') ?? '').', '.($this->run->scheduled_window ?: trans('mail.lease_pickup_receiving_tbc')), ', '),
            'locations' => $assets->groupBy(fn (Asset $asset) => $asset->location?->name ?: ($asset->defaultLoc?->name ?: '—'))->map->count()->sortKeys()->all(),
            // Receiving counts boxes, not serials: one line per model.
            'models' => $assets->groupBy(fn (Asset $asset) => trim(($asset->model->manufacturer->name ?? '').' '.($asset->model->name ?? '')) ?: '—')->map->count()->sortKeys()->all(),
        ]);
    }
}
