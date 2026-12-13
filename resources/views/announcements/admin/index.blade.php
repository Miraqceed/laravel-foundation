@extends('foundation::announcements.admin.layout')

@section('title', __('foundation::announcements.admin.title'))

@section('content')
<div class="fa-header">
<h1>{{ __('foundation::announcements.admin.title') }}</h1>
<a class="fa-button fa-button-primary" href="{{ route('foundation.announcements.admin.create') }}">{{ __('foundation::announcements.admin.new') }}</a>
</div>

@if ($rows->isEmpty())
<p class="fa-empty">{{ __('foundation::announcements.admin.empty') }}</p>
@else
<table class="fa-table">
<thead>
<tr>
<th scope="col">{{ __('foundation::announcements.admin.columns.title') }}</th>
<th scope="col">{{ __('foundation::announcements.admin.columns.important') }}</th>
<th scope="col">{{ __('foundation::announcements.admin.columns.state') }}</th>
<th scope="col">{{ __('foundation::announcements.admin.columns.period') }}</th>
<th scope="col">{{ __('foundation::announcements.admin.columns.reads') }}</th>
<th scope="col">{{ __('foundation::announcements.admin.columns.actions') }}</th>
</tr>
</thead>
<tbody>
@foreach ($rows as $row)
@php($announcement = $row['announcement'])
<tr>
<td>{{ $announcement->title }}</td>
<td>@if ($announcement->important)<span class="fa-badge">{{ __('foundation::announcements.labels.important') }}</span>@endif</td>
<td><span class="fa-state fa-state-{{ $row['state'] }}">{{ __('foundation::announcements.admin.states.'.$row['state']) }}</span></td>
<td>{{ $local($announcement->starts_at) }} 〜 {{ $local($announcement->ends_at) }}</td>
<td>{{ __('foundation::announcements.admin.reads_count', ['count' => $row['readers']]) }}</td>
<td>
<div class="fa-actions">
<a href="{{ route('foundation.announcements.admin.edit', $announcement->public_id) }}">{{ __('foundation::announcements.admin.edit_link') }}</a>
@if ($row['state'] === 'live')
<form method="post" action="{{ route('foundation.announcements.admin.end', $announcement->public_id) }}">
@csrf
<button type="submit" class="fa-link-button">{{ __('foundation::announcements.admin.end_now') }}</button>
</form>
@endif
<a href="{{ route('foundation.announcements.admin.delete', $announcement->public_id) }}">{{ __('foundation::announcements.admin.delete') }}</a>
</div>
</td>
</tr>
@endforeach
</tbody>
</table>
@endif
@endsection
