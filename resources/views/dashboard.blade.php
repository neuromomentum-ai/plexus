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
    <div id="plexus">@if ($published && $current)<div class="plexus-window-reads plexus-wait" role="status">
        <svg class="plexus-mark" aria-hidden="true" width="48" height="48" viewBox="0 0 22 22">
            <path class="plexus-mark-whole" d="M3 11h5M8 11c4 0 3 -7 7 -7h4M8 11c4 0 3 7 7 7h4M8 11h11"/>
            <path class="plexus-mark-run" pathLength="1" d="M3 11h5c4 0 3 -7 7 -7h4"/>
            <path class="plexus-mark-run" pathLength="1" d="M3 11h16"/>
            <path class="plexus-mark-run" pathLength="1" d="M3 11h5c4 0 3 7 7 7h4"/>
        </svg>
        <span aria-hidden="true">Plexus</span>
        <span class="sr-only">Reading…</span>
        <span class="plexus-window-late">Still loading. If nothing changes, reload the page.</span>
    </div>@endif</div>
    <script type="application/json" id="plexus-config">{!! $config !!}</script>
    @if ($published)
        <script type="module" src="{{ asset('vendor/plexus/'.$entry['js']) }}"></script>
    @endif
</body>
</html>
