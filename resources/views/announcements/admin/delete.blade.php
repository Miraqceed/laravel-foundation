@extends('foundation::announcements.admin.layout')

@section('title', __('foundation::announcements.admin.delete_title'))

@section('content')
<p><a href="{{ route('foundation.announcements.admin.index') }}">{{ __('foundation::announcements.admin.back') }}</a></p>
<h1>{{ __('foundation::announcements.admin.delete_title') }}</h1>
<p>{{ __('foundation::announcements.admin.delete_confirm', ['title' => $announcement->title]) }}</p>
<form method="post" action="{{ route('foundation.announcements.admin.destroy', $announcement->public_id) }}">
@csrf
@method('DELETE')
<button type="submit" class="fa-button fa-button-danger">{{ __('foundation::announcements.admin.delete_button') }}</button>
</form>
@endsection
