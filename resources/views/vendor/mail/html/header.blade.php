@props(['url'])
@include('emails.partials.brand-header', ['url' => $url, 'headerContent' => $slot])
