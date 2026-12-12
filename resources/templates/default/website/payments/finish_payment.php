<!DOCTYPE html>
<html lang="{{LANG}}">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>{{title}} | Entre Amigos</title>
    {{refresh}}
    <link href="/storage/images/system/favicon.ico" rel="icon">
    <link href="/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    {{viteAssets}}
</head>

<body class="rf-finish-page">
    <main class="rf-finish">
        <section class="rf-finish__card rf-finish--{{state}} {{motion}}" aria-labelledby="rf-finish-title" {{celebrate}}>
            {{raffle}}
            <div class="rf-finish__status">
                <span class="rf-finish__icon" aria-hidden="true"><i class="bi {{icon}}"></i></span>
                <h1 id="rf-finish-title">{{title}}</h1>
                <p>{{text}}</p>
            </div>
            {{numbers}}
            {{refreshNote}}
            <a class="rf-btn rf-btn--primary rf-btn--block" href="{{URL}}/share/{{shared}}">{{back}}</a>
        </section>
    </main>
</body>

</html>
