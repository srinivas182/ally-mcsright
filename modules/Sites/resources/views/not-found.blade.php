@extends('sites::layout')

{{-- QA 22 Dec (Lakshmi B149): "Page not found" keeps the brokerage's header, menu and search, with ways back. --}}
@section('content')
<main id="main" class="section">
    <div class="wrap prose not-found">
        <h1 class="section-title">Page not found</h1>
        <p class="lead-muted">The page you are looking for has moved or no longer exists.</p>
        <form class="not-found-search" method="get" action="/homes" role="search">
            <label class="sr-only" for="nf-q">Search homes by city, ZIP or address</label>
            <input id="nf-q" name="q" placeholder="City, ZIP or address">
            <button class="btn btn-primary" type="submit">Search homes</button>
        </form>
        <p class="not-found-links"><a class="btn" href="/">Go to the home page</a> <a class="btn" href="/homes">See homes for sale</a> <a class="btn" href="/contact">Contact us</a></p>
    </div>
</main>
@endsection
