<!DOCTYPE html>
<html lang="{{LANG}}">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>{{t:raffle.awaiting_title}} | Entre Amigos</title>
    <link href="/storage/images/system/favicon.ico" rel="icon">
    <link href="/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    {{viteAssets}}
</head>

<body class="rf-finish-page">
    {{site_notice}}
    <main class="rf-finish">
        <section class="rf-finish__card rf-finish--pending" aria-labelledby="rf-awaiting-title" data-raffle-awaiting>
            {{raffle}}
            <div class="rf-finish__status">
                <span class="rf-finish__icon" aria-hidden="true"><i class="bi bi-hourglass-split"></i></span>
                <h1 id="rf-awaiting-title">{{t:raffle.awaiting_title}}</h1>
                <p>{{text}}</p>
            </div>
            {{action}}
        </section>
    </main>
</body>

</html>
