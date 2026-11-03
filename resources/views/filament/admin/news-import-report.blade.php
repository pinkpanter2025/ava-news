{{-- گزارش یک ایمپورت اکسل اخبار: خلاصه و ردیف‌های خطادار (شماره ردیف اکسل و دلیل). همه مقدارها با {{ }} escape می‌شوند. --}}
<div class="space-y-3" dir="rtl">
    <p>
        وضعیت: <strong>{{ $import->status->label() }}</strong>
        — کل ردیف‌ها: {{ \App\Support\PersianFormat::number($import->total_rows) }}
        — واردشده: {{ \App\Support\PersianFormat::number($import->imported_rows) }}
        — خطادار: {{ \App\Support\PersianFormat::number($import->failed_rows) }}
    </p>

    @if ($import->error_message)
        <p class="text-danger-600">{{ $import->error_message }}</p>
    @endif

    @if (! empty($import->errors))
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start">
                    <th class="p-1 text-start">ردیف اکسل</th>
                    <th class="p-1 text-start">دلیل خطا</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($import->errors as $error)
                    <tr class="border-t">
                        <td class="p-1">{{ \App\Support\PersianFormat::number($error['row']) }}</td>
                        <td class="p-1">{{ $error['message'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @elseif ($import->status === \App\Enums\NewsImportStatus::Completed)
        <p>هیچ ردیف خطاداری نبود.</p>
    @endif
</div>
