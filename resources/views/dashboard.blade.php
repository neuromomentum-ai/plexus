<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Plexus</title>
    @foreach ($entry['css'] as $css)
        <link rel="stylesheet" href="{{ asset('vendor/plexus/'.$css) }}">
    @endforeach
</head>
<body>
    @php($notice = 'margin:0;padding:12px 20px;color:#18181B;background:#FFF7ED;font:14px/20px system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif')
    @if (! $published)
        <p role="status" style="{{ $notice }}">The dashboard's files are not published. Run php artisan plexus:install.</p>
    @elseif (! $current)
        <p role="status" style="{{ $notice }}">The dashboard's files are older than the package. Run php artisan plexus:install.</p>
    @endif
    <div id="plexus"></div>
    <script type="application/json" id="plexus-config">{!! $config !!}</script>
    @if ($published)
        <script type="module" src="{{ asset('vendor/plexus/'.$entry['js']) }}"></script>
    @endif
</body>
</html>
