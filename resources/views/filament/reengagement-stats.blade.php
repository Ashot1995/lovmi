@php
    $pct = fn (int $part, int $whole): string => $whole > 0 ? round(100 * $part / $whole).'%' : '—';
@endphp
<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-gray-500">
                <th class="py-2 pe-3">Notification</th>
                <th class="py-2 pe-3 text-right">Sent</th>
                <th class="py-2 pe-3 text-right">Failed</th>
                <th class="py-2 pe-3 text-right">Clicked</th>
                <th class="py-2 pe-3 text-right">Click rate</th>
                <th class="py-2 pe-3 text-right">Returned</th>
                <th class="py-2 pe-3 text-right">Return rate</th>
                <th class="py-2 pe-3 text-right">Registrations completed</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $kind => $row)
                <tr class="border-t border-gray-200 dark:border-white/10">
                    <td class="py-2 pe-3 font-medium">{{ $labels[$kind][0] ?? $kind }}</td>
                    <td class="py-2 pe-3 text-right">{{ $row['sent'] }}</td>
                    <td class="py-2 pe-3 text-right">{{ $row['failed'] }}</td>
                    <td class="py-2 pe-3 text-right">{{ $row['clicked'] }}</td>
                    <td class="py-2 pe-3 text-right text-gray-500">{{ $pct($row['clicked'], $row['sent']) }}</td>
                    <td class="py-2 pe-3 text-right">{{ $row['returned'] }}</td>
                    <td class="py-2 pe-3 text-right text-gray-500">{{ $pct($row['returned'], $row['sent']) }}</td>
                    <td class="py-2 pe-3 text-right">{{ $kind === 'registration' ? $row['registered'] : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
