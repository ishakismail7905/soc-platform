{{--
    The document every PDF report is made from (FR-16). Never sent to a browser: the preview on the
    Reports page includes the body template only, which is why a <style> block is allowed here.
    Nothing in it points to a file or an address, and PdfRenderer would refuse to open one.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $type->label() }} · {{ $subject }}{{ $periodLabel ? ' · '.$periodLabel : '' }}</title>
    <style>
        @page { margin: 48px 44px 60px; }
        body { font-family: "DejaVu Sans"; font-size: 9px; line-height: 1.4; color: #212529; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h3 { font-size: 11px; margin: 16px 0 5px; page-break-after: avoid; }
        h4 { font-size: 9.5px; margin: 10px 0 2px; page-break-after: avoid; }
        p { margin: 0 0 6px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 6px; }
        th, td { text-align: left; vertical-align: top; padding: 3px 5px; border-bottom: 1px solid #dee2e6; word-wrap: break-word; overflow-wrap: anywhere; }
        thead th { background: #eef0f3; }
        tr { page-break-inside: avoid; }
        .text-body-secondary { color: #5c636a; }
        .text-pre-wrap { white-space: pre-wrap; }
        .marking { color: #5c636a; margin-bottom: 2px; }
        .cover { page-break-after: always; padding-top: 220px; }
        .cover h1 { font-size: 26px; }
        .cover .for { font-size: 16px; margin-bottom: 20px; }
        .footer { position: fixed; bottom: -36px; left: 0; right: 0; font-size: 8px; color: #5c636a; border-top: 1px solid #dee2e6; padding-top: 4px; }
        .footer .page:after { content: counter(page); }
    </style>
</head>
<body>
    @php($marking = $type->isInternal() ? 'Internal · not for the client' : 'Prepared for '.$subject)
    <div class="footer">Ardia Nexus SOC · {{ $marking }} · Page <span class="page"></span></div>

    <div class="{{ $type->isInternal() ? '' : 'cover' }}">
        <p class="marking">Ardia Nexus SOC · {{ $marking }}</p>
        <h1>{{ $type->label() }}</h1>
        <p class="for">{{ $subject }}{{ $periodLabel ? ' · '.$periodLabel : '' }}</p>
        <p class="text-body-secondary">
            Generated{{ $generatedBy ? ' by '.$generatedBy : '' }} on {{ $generatedAt->format('d M Y H:i') }} MYT. Case statuses are as of that time.
        </p>
    </div>

    @include($body['view'], $body['data'])
</body>
</html>
