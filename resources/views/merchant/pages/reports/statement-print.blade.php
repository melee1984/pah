<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $statement->reference }} | Statement of account</title>
    <link rel="stylesheet" href="{{ asset('adminlte/dist/css/adminlte.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/admin-portal.css') }}?v=20261210-statement-print">
</head>
<body class="pahatud-admin pahatud-merchant">
    <main class="container-fluid">
        <div class="statement-view-toolbar no-print">
            <span>Choose “Save as PDF” in your browser to download the statement.</span>
            <button class="btn admin-btn-primary" type="button" onclick="window.print()">Print / Save as PDF</button>
        </div>
        @include('statements.partials.details')
    </main>
    <script>
        window.addEventListener('load', function () {
            window.print();
        }, { once: true });
    </script>
</body>
</html>
