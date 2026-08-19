@extends('layouts.app')

@section('content')

<section class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8 text-center mb-5">
            <h1 style="color: var(--green-dark); font-weight: 600;">Sustainability at HITPack</h1>
            <p class="text-muted mt-3">
                Every product we sell is chosen for what happens to it after it's thrown away — not just
                how it looks on the table.
            </p>
        </div>
    </div>

    <div class="row g-4 justify-content-center">
        <div class="col-md-4 text-center">
            <i class="bi bi-recycle fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">Compostable Materials</h5>
            <p class="text-muted">
                Our range is made from bagasse (sugarcane fibre), corn starch, kraft paper, and PLA —
                materials that break down naturally instead of persisting for centuries like plastic.
            </p>
        </div>
        <div class="col-md-4 text-center">
            <i class="bi bi-droplet-half fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">Lower Environmental Impact</h5>
            <p class="text-muted">
                Choosing biodegradable packaging reduces the plastic waste that ends up in landfills,
                waterways, and oceans.
            </p>
        </div>
        <div class="col-md-4 text-center">
            <i class="bi bi-chat-dots-fill fs-1" style="color: var(--green-mid);"></i>
            <h5 class="mt-3">Ask Our AI Assistant</h5>
            <p class="text-muted">
                Curious whether a material is compostable at home or only industrially, or whether it's
                microwave-safe? Ask the chat assistant on any page for a straight answer grounded in our
                actual product data.
            </p>
        </div>
    </div>
</section>

@endsection
