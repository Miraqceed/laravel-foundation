{{-- お知らせの運営の画面の枠。JavaScript とインラインの style を使わない（CSP の厳しい画面でも動く） --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('title') - {{ __('foundation::announcements.admin.title') }}</title>
<link rel="stylesheet" href="{{ app(\Miraqceed\Foundation\Announcements\Announcements::class)->assetUrl('admin.css') }}">
@yield('head')
</head>
<body class="fa-admin">
{{-- アプリの管理画面へ戻る帯（設定 foundation.announcements.admin.back_route・back_url。どちらもなければ出さない） --}}
@php($back = app(\Miraqceed\Foundation\Announcements\Announcements::class)->adminBackLink())
@if ($back !== null)
<nav class="fa-topbar" aria-label="{{ __('foundation::announcements.admin.app_nav') }}">
<div class="fa-topbar-inner">
<a class="fa-back" href="{{ $back['url'] }}"><span aria-hidden="true">‹</span> {{ $back['label'] }}</a>
</div>
</nav>
@endif
<main class="fa-main">
@if (session('status'))
<p class="fa-status" role="status">{{ session('status') }}</p>
@endif
@yield('content')
</main>
</body>
</html>
