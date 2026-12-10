<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Certificate of signing – {{ $signature->custodian->name }}</title>
    @include('pdf.partials.declaration-styles')
</head>
<body>
    <p class="eyebrow">Safe People Registry</p>
    <h1>User declaration – certificate of signing</h1>
    <table class="meta">
        <tr><th>Data Custodian</th><td>{{ $signature->custodian->name }}</td></tr>
        <tr><th>Declaration version</th><td>{{ $signature->version->version }}</td></tr>
        <tr><th>Signed by</th><td>{{ $signature->signed_name }}</td></tr>
        <tr><th>Registry ID</th><td>{{ $signature->registry_id }}</td></tr>
        <tr><th>Signed</th><td>{{ $signature->signed_at->utc()->format('j F Y, H:i:s') }} UTC</td></tr>
        <tr><th>Expires</th><td>{{ $signature->expires_at ? $signature->expires_at->utc()->format('j F Y') : 'Does not expire' }}</td></tr>
    </table>

    <div class="body">{{ $signature->version->body }}</div>

    <h2>Electronic signature</h2>
    <p class="typed">{{ $signature->signed_name }}</p>
    <p class="hint">Signed electronically by typing their name, while signed in to the Safe People Registry.</p>

    <h2>Evidence</h2>
    <table class="meta small">
        <tr><th>Signature reference</th><td>{{ $signature->id }}</td></tr>
        <tr><th>Declaration fingerprint (SHA-256)</th><td class="mono">{{ $signature->content_hash }}</td></tr>
        <tr><th>IP address</th><td>{{ $signature->ip_address ?? 'Not recorded' }}</td></tr>
        <tr><th>Browser</th><td>{{ $signature->user_agent ?? 'Not recorded' }}</td></tr>
        <tr><th>Seal (HMAC-SHA256)</th><td class="mono">{{ $signature->seal }}</td></tr>
    </table>
    <p class="footer">The seal is checked against the Registry's own record. A copy of this certificate is not proof on its own if the record has been changed.</p>
</body>
</html>
