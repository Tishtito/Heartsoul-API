<!DOCTYPE html>
<html>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; line-height: 1.5;">
    <h2 style="margin-bottom: 4px;">New enquiry from theheartsoul.co.ke</h2>
    <p style="color: #6b7280; margin-top: 0;">Received {{ $contact->created_at->timezone(config('app.timezone'))->format('j M Y, H:i') }}</p>

    <table cellpadding="6" style="border-collapse: collapse;">
        <tr><td><strong>Name</strong></td><td>{{ $contact->name }}</td></tr>
        <tr><td><strong>Email</strong></td><td>{{ $contact->email }}</td></tr>
        @if ($contact->phone)
            <tr><td><strong>Phone</strong></td><td>{{ $contact->phone }}</td></tr>
        @endif
        @if ($contact->subject)
            <tr><td><strong>Subject</strong></td><td>{{ $contact->subject }}</td></tr>
        @endif
    </table>

    <p><strong>Message</strong></p>
    <p style="white-space: pre-line;">{{ $contact->message }}</p>

    <p style="color: #6b7280; font-size: 12px;">Reply to this email to answer {{ $contact->name }} directly.</p>
</body>
</html>
