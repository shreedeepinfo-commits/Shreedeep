{{-- Shown when there is no panel page to go back to. No database or session needed. --}}
@php $code = $exception->getStatusCode(); @endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Something is not right</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; box-sizing: border-box; background: #f1f5f9; color: #1e293b; font: 16px/1.5 Poppins, system-ui, sans-serif; }
        main { max-width: 26rem; background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 32px; }
        h1 { font-size: 22px; line-height: 1.3; margin: 0 0 8px; } p { margin: 0 0 24px; color: #475569; }
        a { display: inline-block; padding: 12px 20px; border-radius: 12px; background: #0B4E99; color: #fff; font-weight: 600; text-decoration: none; }
    </style>
</head>
<body>
<main>
    <h1>{{ $code === 503 ? 'We are updating the panel' : ($code >= 500 ? 'Something went wrong' : 'This page cannot be opened') }}</h1>
    <p>{{ $code === 503 ? 'It will be back in a minute or two. Please refresh this page.' : \App\Support\ErrorPopup::message($code, $exception) }}</p>
    @if ($code !== 503)<a href="/">Go to the panel</a>@endif
</main>
</body>
</html>
