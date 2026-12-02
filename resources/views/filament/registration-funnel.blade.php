@php
    $fmt = function (?int $s): string {
        if ($s === null) return '—';
        if ($s < 60) return $s.' s';
        if ($s < 3600) return intdiv($s, 60).' min '.($s % 60).' s';
        return intdiv($s, 3600).' h '.intdiv($s % 3600, 60).' min';
    };
    $worst = collect($rows)->filter(fn ($r) => $r['reached'] > 0)->sortByDesc('dropoff')->first();
@endphp
<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-gray-500">
                <th class="py-2 pe-3">#</th>
                <th class="py-2 pe-3">Step</th>
                <th class="py-2 pe-3 text-right">Reached</th>
                <th class="py-2 pe-3 text-right">Completed</th>
                <th class="py-2 pe-3 text-right" title="Chose Skip at an optional step (photos) and moved on">of which skipped</th>
                <th class="py-2 pe-3 text-right">Did not continue</th>
                <th class="py-2 pe-3 text-right">of which ongoing / abandoned / ended</th>
                <th class="py-2 pe-3 text-right">Drop-off</th>
                <th class="py-2 pe-3 text-right">Avg time</th>
                <th class="py-2 pe-3 text-right">Median time</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr class="border-t border-gray-200 dark:border-white/10 {{ $worst && $worst['index'] === $row['index'] && $row['dropoff'] > 0 ? 'bg-danger-50 dark:bg-danger-950/30' : '' }}">
                    <td class="py-2 pe-3 text-gray-500">{{ $row['index'] }}</td>
                    <td class="py-2 pe-3 font-medium">{{ $labels[$row['step']] ?? $row['step'] }}</td>
                    <td class="py-2 pe-3 text-right">{{ $row['reached'] }}</td>
                    <td class="py-2 pe-3 text-right">{{ $row['completed'] }}</td>
                    <td class="py-2 pe-3 text-right text-gray-500">{{ $row['skipped'] > 0 ? $row['skipped'] : '—' }}</td>
                    <td class="py-2 pe-3 text-right">{{ $row['stopped'] }}</td>
                    <td class="py-2 pe-3 text-right text-gray-500">{{ $row['ongoing'] }} / {{ $row['abandoned'] }} / {{ $row['ended'] }}</td>
                    <td class="py-2 pe-3 text-right {{ $row['dropoff'] >= 20 ? 'text-danger-600 font-semibold' : '' }}">{{ $row['reached'] > 0 ? $row['dropoff'].'%' : '—' }}</td>
                    <td class="py-2 pe-3 text-right">{{ $fmt($row['avg_seconds']) }}</td>
                    <td class="py-2 pe-3 text-right">{{ $fmt($row['median_seconds']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @php($photos = collect($rows)->firstWhere('step', 'photos'))
    @if ($photos && $photos['skipped'] > 0)
        <p class="mt-3 text-sm">Photos are optional: <strong>{{ $photos['skipped'] }}</strong> of {{ $photos['completed'] }} who completed the photo step skipped it. They continued registration and are not counted as abandoned.</p>
    @endif
    @if ($worst && $worst['dropoff'] > 0)
        <p class="mt-3 text-sm">Highest drop-off: <strong>{{ $labels[$worst['step']] ?? $worst['step'] }}</strong> ({{ $worst['dropoff'] }}% of {{ $worst['reached'] }} who reached it did not continue).</p>
    @endif
</div>
