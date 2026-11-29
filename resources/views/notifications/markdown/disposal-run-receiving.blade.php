@component('mail::message')
# {{ trans('mail.disposal_receiving_heading') }}

{{ trans('mail.disposal_receiving_intro', ['count' => $assets->count()]) }}

@if ($updated)
{{ trans('mail.disposal_receiving_updated') }}
@endif

**{{ trans('mail.lease_pickup_receiving_when') }}** {{ $when }}

@if (filled($run->collector))
**{{ trans('mail.disposal_receiving_collector') }}** {{ $run->collector }}
@endif

@if (filled($run->reference))
**{{ trans('mail.disposal_receiving_reference') }}** {{ $run->reference }}
@endif

@if (count($locations) && array_keys($locations) !== ['—'])
**{{ trans('mail.lease_pickup_receiving_where') }}** {{ collect($locations)->map(fn ($count, $room) => $room.' ('.$count.')')->implode(', ') }}
@endif

<x-mail::table>

| {{ trans('general.asset_model') }} | {{ trans('mail.lease_pickup_receiving_col_qty') }} |
| :- | -: |
@foreach ($models as $model => $count)
| {{ $model }} | {{ $count }} |
@endforeach
| **{{ trans('mail.lease_pickup_receiving_total') }}** | **{{ $assets->count() }}** |

</x-mail::table>

@isset($sender)
{{ trans('mail.lease_pickup_receiving_signoff', ['name' => $sender->full_name ?: $sender->email]) }}
@endisset
@endcomponent
