<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Two-factor sign-in reset</title></head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#374151;font-size:15px;line-height:1.6;">
    <p>Hi {{ $name }},</p>
    <p>Edfundo has reset the two-factor sign-in on your Edfundo Pay login. Next time you sign in you'll be asked to scan a new QR code with your authenticator app. Remove the old "Edfundo Pay" entry from the app first.</p>
    <p><a href="{{ route('merchant.login') }}">Sign in to Edfundo Pay</a></p>
    <p><strong>Didn't ask for this?</strong> Contact Edfundo straight away and change your password.</p>
</body>
</html>
