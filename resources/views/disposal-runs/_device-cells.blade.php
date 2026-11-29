@php($room = \App\Http\Controllers\DisposalRunsController::locationOf($asset))
<td class="dr-clip" title="{{ $asset->name }}">{{ $asset->name }}</td>
<td class="dr-clip" title="{{ $asset->model?->name }}">{{ $asset->model?->name }}</td>
<td><a class="js-lightbox" href="{{ route('hardware.show', $asset->id) }}">{{ $asset->asset_tag }}</a></td>
<td>{{ $asset->serial }}</td>
<td class="dr-clip" title="{{ $room }}">{{ $room }}</td>
