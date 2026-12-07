<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>2FA help needed</title></head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#374151;font-size:15px;line-height:1.6;">
    <p><strong>A merchant user can't get their sign-in code.</strong> They entered the correct password and asked for help.</p>
    <table cellpadding="4" cellspacing="0">
        <tr><td><strong>Business</strong></td><td>{{ $merchant->merchant_trading_name ?: $merchant->name }}</td></tr>
        <tr><td><strong>Person</strong></td><td>{{ $person->name }}{{ $person instanceof \App\Models\MerchantUser ? ' (team member, ' . $person->roleLabel() . ')' : ' (main account login)' }}</td></tr>
        <tr><td><strong>Email</strong></td><td>{{ $person->email }}</td></tr>
        <tr><td><strong>Phone given</strong></td><td>{{ $phone ?: 'Not given' }}</td></tr>
        <tr><td><strong>Message</strong></td><td>{{ $note ?: 'None' }}</td></tr>
    </table>
    <p><strong>Before resetting, confirm it really is them</strong>, for example by calling a number you already hold for this business (not only the one typed above). Someone who has stolen a password would send the same request.</p>
    <p>Then reset it here: <a href="{{ route('admin.merchants.show', $merchant->id) }}">{{ route('admin.merchants.show', $merchant->id) }}</a></p>
</body>
</html>
