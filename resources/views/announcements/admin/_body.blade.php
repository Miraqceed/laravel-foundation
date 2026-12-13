{{-- 本文の部分の並び（Announcements\Body::parse）を描く。文字は必ずエスケープし、部分の間に空白を挟まない --}}
@php
    $html = '';
    foreach ($parts as $part) {
        $html .= match ($part['t']) {
            'br' => '<br>',
            'link' => '<a href="'.e($part['href']).'"'.($part['external'] ? ' target="_blank" rel="noopener noreferrer"' : '').'>'.e($part['v']).'</a>'
                .($part['external'] ? '<span class="fa-visually-hidden">'.e(__('foundation::announcements.labels.new_tab')).'</span>' : ''),
            default => e($part['v']),
        };
    }
@endphp
{!! $html !!}
