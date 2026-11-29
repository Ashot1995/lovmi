@php
    /** @var iterable<\App\Models\ProfilePhoto> $photos */
    $photos = $getState() ?? [];
    $size = (int) ($size ?? 160);
@endphp
{{-- Images are streamed by the authenticated admin proxy. A Telegram URL or file id never reaches the browser. --}}
<div style="display:flex;flex-wrap:wrap;gap:8px;">
    @forelse ($photos as $photo)
        <a href="{{ route('admin.photos.show', ['photo' => $photo->id]) }}" target="_blank" rel="noopener noreferrer">
            <img
                src="{{ route('admin.photos.show', ['photo' => $photo->id]) }}"
                alt="Photo {{ $photo->position + 1 }}"
                loading="lazy"
                referrerpolicy="no-referrer"
                style="width:{{ $size }}px;height:{{ $size }}px;object-fit:cover;border-radius:8px;background:#e5e7eb;"
            >
        </a>
    @empty
        <span style="color:#6b7280;font-size:0.875rem;">No photos</span>
    @endforelse
</div>
