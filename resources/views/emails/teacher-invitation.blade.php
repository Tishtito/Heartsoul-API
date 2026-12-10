<!DOCTYPE html>
<html>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; line-height: 1.5;">
    <h2 style="margin-bottom: 4px;">Welcome to the {{ config('app.name') }} teacher portal</h2>

    <p>Hello {{ $name }},</p>

    <p>
        An account has been created for you{{ $schoolName ? ' at '.$schoolName : '' }}.
        You can now sign in to the teacher portal to take your class registers.
    </p>

    <table cellpadding="6" style="border-collapse: collapse;">
        <tr><td><strong>Portal</strong></td><td><a href="{{ $portalUrl }}">{{ $portalUrl }}</a></td></tr>
        <tr><td><strong>Login</strong></td><td>{{ $login }}</td></tr>
        <tr>
            <td><strong>Temporary password</strong></td>
            <td><span style="font-family: 'Courier New', monospace; font-size: 16px; background: #f3f4f6; padding: 4px 8px; border-radius: 4px;">{{ $password }}</span></td>
        </tr>
    </table>

    <p>
        <a href="{{ $portalUrl }}" style="display: inline-block; background: #2563eb; color: #ffffff; padding: 10px 18px; border-radius: 6px; text-decoration: none;">Sign in</a>
    </p>

    <p>When you first sign in you will be asked to choose your own password. The temporary password stops working once you have changed it.</p>

    <p style="color: #6b7280; font-size: 12px;">Do not share this email. If you were not expecting it, please contact your school administrator.</p>
</body>
</html>
