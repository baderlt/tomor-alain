@extends('layouts.store')
@php
    $title = $page->localized('seo_title') ?: $page->localized('title');
    $description = $page->localized('seo_description');
@endphp
@section('content')
<div class="page-hero"><div class="container"><h1>{{ $page->localized('title') }}</h1></div></div>
<article class="section container prose">{!! nl2br(e($page->localized('content'))) !!}</article>
@endsection
