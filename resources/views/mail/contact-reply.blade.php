<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $mailSubject }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Tahoma,Arial,sans-serif;direction:rtl;text-align:right;color:#1f2937;line-height:1.9;">
    <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;">
        <p style="margin:0 0 12px;">{{ $recipientName }} عزیز، سلام</p>

        {{-- متن پاسخ متن ساده است؛ escape با {{ }} انجام می‌شود و خط‌های جدید حفظ می‌شود --}}
        <div style="margin:0 0 20px;white-space:pre-line;">{{ $replyBody }}</div>

        <p style="margin:0 0 4px;">با احترام،<br>تحریریه آوا نیوز</p>

        <hr style="border:none;border-top:1px solid #e5e7eb;margin:20px 0;">
        <p style="margin:0 0 6px;font-size:12px;color:#6b7280;">پیام شما:</p>
        <div style="font-size:13px;color:#6b7280;white-space:pre-line;">{{ $originalBody }}</div>
    </div>
</body>
</html>
