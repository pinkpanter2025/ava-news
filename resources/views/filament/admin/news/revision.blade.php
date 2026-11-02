{{-- نمایش یک نسخه تاریخچه خبر؛ همه مقدارها با {{ }} escape می‌شوند (متن خبر هم بدون HTML نمایش داده می‌شود) --}}
<div style="overflow-x:auto">
    <table style="width:100%; border-collapse:collapse; font-size:0.875rem">
        <thead>
            <tr style="text-align:right">
                <th style="padding:0.5rem; width:12%">فیلد</th>
                <th style="padding:0.5rem">فارسی</th>
                <th style="padding:0.5rem">انگلیسی</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr style="border-top:1px solid rgba(128,128,128,0.3); vertical-align:top">
                    <td style="padding:0.5rem; font-weight:600; white-space:nowrap">
                        {{ $row['label'] }}
                        @if ($row['changed'])
                            <span style="color:#d97706; font-weight:700">(تغییر کرده)</span>
                        @endif
                    </td>
                    <td style="padding:0.5rem; white-space:pre-wrap">{{ $row['fa'] !== '' ? $row['fa'] : '—' }}</td>
                    <td style="padding:0.5rem; white-space:pre-wrap" dir="ltr">
                        @if ($row['en'] !== null)
                            {{ $row['en'] !== '' ? $row['en'] : '—' }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
