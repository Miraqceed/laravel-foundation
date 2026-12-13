@extends('foundation::announcements.admin.layout')

@php($heading = $preview !== null ? __('foundation::announcements.admin.preview') : ($announcement ? __('foundation::announcements.admin.edit') : __('foundation::announcements.admin.new')))

@section('title', $heading)

@if ($preview !== null)
@section('head')
{{ app(\Miraqceed\Foundation\Announcements\Announcements::class)->scripts() }}
@endsection
@endif

@section('content')
<p><a href="{{ route('foundation.announcements.admin.index') }}">{{ __('foundation::announcements.admin.back') }}</a></p>
<h1>{{ $heading }}</h1>

@if ($preview !== null)
<section class="fa-preview" aria-labelledby="fa-preview-heading">
<h2 id="fa-preview-heading">{{ __('foundation::announcements.admin.preview') }}</h2>
<p class="fa-note">{{ __('foundation::announcements.admin.preview_note') }}</p>
@if ($preview['problems'] !== [])
<ul class="fa-errors">
@foreach ($preview['problems'] as $problem)
<li>{{ $problem }}</li>
@endforeach
</ul>
@endif
{{-- 利用者の画面と同じ部品で描く（API を呼ばず、JSON のデータだけを読む）。部品の中の要素は、スクリプトが動かないときの代わりの表示 --}}
@if ($preview['important'])
<h3>{{ __('foundation::announcements.admin.preview_banner') }}</h3>
<foundation-announcement-banner preview>
<script type="application/json">{!! $preview['json'] !!}</script>
<div class="fa-sample-banner">
<p class="fa-sample-head"><span class="fa-badge">{{ __('foundation::announcements.labels.important') }}</span> <strong>{{ $preview['title'] }}</strong></p>
<div class="fa-sample-body">@include('foundation::announcements.admin._body', ['parts' => $preview['body']])</div>
</div>
</foundation-announcement-banner>
@endif
<h3>{{ __('foundation::announcements.admin.preview_item') }}</h3>
<foundation-announcement-bell preview>
<script type="application/json">{!! $preview['json'] !!}</script>
<div class="fa-sample-item">
<p class="fa-sample-head">@if ($preview['important'])<span class="fa-badge">{{ __('foundation::announcements.labels.important') }}</span> @endif<strong>{{ $preview['title'] }}</strong></p>
<div class="fa-sample-body">@include('foundation::announcements.admin._body', ['parts' => $preview['body']])</div>
</div>
</foundation-announcement-bell>
</section>
@endif

@if ($errors->any())
<div class="fa-errors" role="alert">
<p>{{ __('foundation::announcements.admin.errors') }}</p>
<ul>
@foreach ($errors->all() as $error)
<li>{{ $error }}</li>
@endforeach
</ul>
</div>
@endif

<form method="post" class="fa-form" action="{{ $announcement ? route('foundation.announcements.admin.update', $announcement->public_id) : route('foundation.announcements.admin.store') }}">
@csrf
@if ($announcement)
@method('PUT')
<input type="hidden" name="editing" value="{{ $announcement->public_id }}">
@endif

<div class="fa-field">
<label for="fa-title">{{ __('foundation::announcements.admin.fields.title') }}</label>
<input type="text" id="fa-title" name="title" value="{{ old('title', $values['title']) }}" maxlength="{{ \Miraqceed\Foundation\Announcements\Body::TITLE_MAX }}" required>
</div>

<div class="fa-field">
<label for="fa-body">{{ __('foundation::announcements.admin.fields.body') }}</label>
<textarea id="fa-body" name="body" rows="8" maxlength="{{ \Miraqceed\Foundation\Announcements\Body::MAX_LENGTH }}" aria-describedby="fa-body-help">{{ old('body', $values['body']) }}</textarea>
<p id="fa-body-help" class="fa-help">{{ __('foundation::announcements.admin.body_help') }}</p>
</div>

<div class="fa-field fa-check">
<input type="hidden" name="important" value="0">
<input type="checkbox" id="fa-important" name="important" value="1"@checked(old('important', $values['important']))>
<label for="fa-important">{{ __('foundation::announcements.admin.fields.important') }}</label>
</div>

<div class="fa-row">
<div class="fa-field">
<label for="fa-starts-at">{{ __('foundation::announcements.admin.fields.starts_at') }}</label>
<input type="datetime-local" id="fa-starts-at" name="starts_at" value="{{ old('starts_at', $values['starts_at']) }}" required>
</div>
<div class="fa-field">
<label for="fa-ends-at">{{ __('foundation::announcements.admin.fields.ends_at') }}</label>
<input type="datetime-local" id="fa-ends-at" name="ends_at" value="{{ old('ends_at', $values['ends_at']) }}" required>
</div>
</div>
<p class="fa-help">{{ __('foundation::announcements.admin.timezone_note', ['timezone' => $timezone]) }}</p>

<div class="fa-buttons">
<button type="submit" class="fa-button" formaction="{{ route('foundation.announcements.admin.preview') }}" formnovalidate>{{ __('foundation::announcements.admin.show_preview') }}</button>
<button type="submit" class="fa-button" name="status" value="draft">{{ __('foundation::announcements.admin.save_draft') }}</button>
<button type="submit" class="fa-button fa-button-primary" name="status" value="published">{{ __('foundation::announcements.admin.publish') }}</button>
</div>
</form>
@endsection
