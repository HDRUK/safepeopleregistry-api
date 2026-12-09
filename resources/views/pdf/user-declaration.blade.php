<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>User declaration – {{ $custodian->name }}</title>
    @include('pdf.partials.declaration-styles')
</head>
<body>
    <p class="eyebrow">Safe People Registry</p>
    <h1>User declaration</h1>
    <table class="meta">
        <tr><th>Data Custodian</th><td>{{ $custodian->name }}</td></tr>
        <tr><th>Version</th><td>{{ $version->version }} ({{ $version->created_at?->format('j F Y') }})</td></tr>
    </table>

    <div class="body">{{ $version->body }}</div>

    <h2>Signature</h2>
    <p class="hint">Sign this declaration online in your Safe People Registry account. If you need a paper copy for your records, print and sign below.</p>
    <table class="sign">
        <tr><th>Full name</th><td class="line"></td></tr>
        <tr><th>Signature</th><td class="line tall"></td></tr>
        <tr><th>Date</th><td class="line"></td></tr>
    </table>

    <p class="footer">Declaration fingerprint (SHA-256): {{ $version->content_hash }}</p>
</body>
</html>
