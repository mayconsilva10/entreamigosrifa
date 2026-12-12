<!DOCTYPE html>
<html lang="{{LANG}}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{title}}</title>
    <meta name="description" content="{{meta_description}}">
    <meta name="theme-color" content="#820ad1">
    <link rel="canonical" href="{{meta_url}}">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="{{t:common.og_locale}}">
    <meta property="og:site_name" content="Entre Amigos Rifa">
    <meta property="og:title" content="{{title}}">
    <meta property="og:description" content="{{meta_description}}">
    <meta property="og:url" content="{{meta_url}}">
    <meta property="og:image" content="{{meta_image}}">
    <meta name="twitter:card" content="summary_large_image">

    <link href="/storage/images/system/favicon.ico" rel="icon">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    {{viteAssets}}

    <script async src="https://www.googletagmanager.com/gtag/js?id=G-RMZ4BVVB2R"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'G-RMZ4BVVB2R');
    </script>
</head>
<body class="st-body">
    {{site_notice}}
    {{content}}
</body>
</html>
