@extends('layouts.app')

@push('styles')
    @vite('resources/css/home.css')
@endpush

@section('content')


<section class="hero-section snap-section">
    <div class="hero-left">
        <div class="hero-inner">

            <div class="hero-pill">
                <span class="pill-dot"></span>
                Certified sustainable packaging
            </div>

            <h1 class="hero-title">
                HITPack<br>
                <em>Your Trusted<br>Eco-Packaging</em>
            </h1>

            <p class="hero-sub">
                Biodegradable, compostable, and 100% recyclable packaging —
                made from the earth, returned to the earth.
            </p>

            <div class="hero-ctas">
                <a href="/product" class="btn-primary-eco">Shop Now</a>
                <a href="#categories" class="btn-text-eco">View catalogue →</a>
            </div>

            <div class="hero-stats">
                <div class="stat">
                    <div class="stat-num" data-count="{{ count($products) }}" data-suffix="+">0</div>
                    <div class="stat-label">Products</div>
                </div>
                <div class="stat">
                    <div class="stat-num" data-count="{{ count($categories) }}">0</div>
                    <div class="stat-label">Categories</div>
                </div>
                <div class="stat">
                    <div class="stat-num" data-count="0" data-suffix="g">0g</div>
                    <div class="stat-label">Net Carbon</div>
                </div>
            </div>

        </div>
    </div>

    <div class="hero-right">

        <div class="carousel-badge">100% Biodegradable</div>
        <div class="carousel-progress" id="carouselProgress"></div>

        <div class="carousel-track" id="carouselTrack">
            @forelse ($products as $i => $product)
                <a href="{{ route('product.show', $product['slug']) }}" class="carousel-slide {{ $i === 0 ? 'active' : '' }}" data-index="{{ $i }}">
                    @if (!empty($product['image']))
                        <img src="{{ $product['image'] }}"
                             alt="{{ $product['name'] }}"
                             class="slide-img"
                             loading="{{ $i === 0 ? 'eager' : 'lazy' }}">
                    @else
                        <div class="slide-placeholder">
                            <div class="ph-icon">📦</div>
                            <div class="ph-label">No image</div>
                        </div>
                    @endif

                    <div class="slide-overlay"></div>

                    <div class="slide-caption">
                        @if (!empty($product['category']))
                            <div class="slide-category">{{ $product['category'] }}</div>
                        @endif
                        <div class="slide-name">{{ $product['name'] }}</div>
                        <div class="slide-desc">{{ Str::limit($product['description'] ?? '', 65) }}</div>
                        <div class="slide-footer">
                            <div class="slide-price">RM {{ number_format($product['price'], 2) }}</div>
                            @if (!empty($product['pcs_per_ctn']))
                                <div class="slide-ctn">{{ $product['pcs_per_ctn'] }} pcs/ctn</div>
                            @endif
                        </div>
                    </div>

                </a>
            @empty
                <div class="carousel-slide active">
                    <div class="slide-placeholder">
                        <div class="ph-icon">📦</div>
                        <div class="ph-label">Add products in Supabase</div>
                    </div>
                </div>
            @endforelse
        </div>

        @if (count($products) > 1)
            <button class="carousel-arrow arrow-prev" id="prevBtn">&#8592;</button>
            <button class="carousel-arrow arrow-next" id="nextBtn">&#8594;</button>
        @endif

        <div class="carousel-dots" id="carouselDots">
            @foreach ($products->take(10) as $i => $product)
                <button class="c-dot {{ $i === 0 ? 'active' : '' }}" data-i="{{ $i }}"></button>
            @endforeach
            @if (count($products) > 10)
                <span class="c-dot-more">+{{ count($products) - 10 }}</span>
            @endif
        </div>

    </div>
</section>

<section class="categories-section snap-section" id="categories">
    <div class="container">

        <p class="section-label">Browse by category</p>
        <h2 class="section-title">Our Product Range</h2>
        <p class="section-sub">100% biodegradable alternatives for every packaging need</p>

        @php
            $categoryConfig = [
                'Cups'       => ['icon' => 'bi-cup-hot-fill',  'color' => 'cat-cups',       'desc' => 'Paper & corn starch cups for hot and cold beverages.',        'count' => $products->where('category', 'Cups')->count()],
                'Containers' => ['icon' => 'bi-box-seam-fill', 'color' => 'cat-containers', 'desc' => 'Food-grade bowls and containers for takeaway meals.',          'count' => $products->where('category', 'Containers')->count()],
                'Utensils'   => ['icon' => 'bi-scissors',      'color' => 'cat-utensils',   'desc' => 'Compostable cutlery sets — forks, spoons and knives.',         'count' => $products->where('category', 'Utensils')->count()],
                'Carry Bags' => ['icon' => 'bi-bag-fill',      'color' => 'cat-bags',       'desc' => 'Kraft paper and biodegradable carry bags in all sizes.',       'count' => $products->where('category', 'Carry Bags')->count()],
                'Trays'      => ['icon' => 'bi-grid-fill',     'color' => 'cat-trays',      'desc' => 'Pulp and bagasse trays for food service and retail.',          'count' => $products->where('category', 'Trays')->count()],
            ];
        @endphp

        <div class="cat-grid">
            @foreach ($categoryConfig as $catName => $cat)
                <a href="{{ route('product.index', ['category' => $catName]) }}" class="cat-card {{ $cat['color'] }}">
                    <div class="cat-card-inner">
                        <div class="cat-icon-wrap">
                            <i class="bi {{ $cat['icon'] }}"></i>
                        </div>
                        <h3 class="cat-name">{{ $catName }}</h3>
                        <p class="cat-desc">{{ $cat['desc'] }}</p>
                        <div class="cat-footer">
                            <span class="cat-count">{{ $cat['count'] }} products</span>
                            <span class="cat-arrow">→</span>
                        </div>
                    </div>
                </a>
            @endforeach
        </div>

    </div>
</section>

<section class="featured-section snap-section">

    {{-- Animated leaf background (CSS-driven, no JS needed) --}}
    <div class="leaves-bg" aria-hidden="true">
        @for ($l = 1; $l <= 8; $l++)
            <i class="bi bi-leaf-fill leaf-float leaf-{{ $l }}"></i>
        @endfor
    </div>

    <div class="container" style="position: relative; z-index: 2;">

        <p class="section-label">From our catalogue</p>
        <h2 class="section-title">Featured Products</h2>
        <p class="section-sub">Bestselling eco-friendly packaging trusted by businesses across Malaysia</p>

        @php
            // up to 5 products per category, rotated client-side
            $featuredGroups = $products->groupBy('category')->map(fn($group) => $group->take(5)->values());
        @endphp

        <div class="products-grid">
            @foreach ($featuredGroups as $catName => $group)
                @php $first = $group[0]; @endphp
                <a href="{{ route('product.show', $first['slug']) }}"
                   class="product-card"
                   @if ($group->count() > 1) data-rotate data-index="{{ $loop->index }}" @endif>

                    <div class="product-img-wrap">
                        @foreach ($group as $i => $product)
                            <div class="feat-slide {{ $i === 0 ? 'active' : '' }}"
                                 data-slug="{{ $product['slug'] }}"
                                 data-code="{{ $product['code'] ?? '' }}"
                                 data-name="{{ $product['name'] }}"
                                 data-desc="{{ Str::limit($product['description'] ?? '', 55) }}"
                                 data-price="{{ number_format($product['price'], 2) }}"
                                 data-ctn="{{ $product['pcs_per_ctn'] ?? '' }}">
                                @if (!empty($product['image']))
                                    <img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" class="product-img">
                                @else
                                    <div class="product-img-placeholder">📦</div>
                                @endif
                            </div>
                        @endforeach
                        <div class="product-cat-badge">{{ $catName }}</div>
                    </div>

                    <div class="product-info">
                        <div class="product-code">{{ $first['code'] ?? '' }}</div>
                        <h4 class="product-name">{{ $first['name'] }}</h4>
                        <p class="product-desc">{{ Str::limit($first['description'] ?? '', 55) }}</p>
                        <div class="product-footer">
                            <div class="product-price">RM {{ number_format($first['price'], 2) }}</div>
                            @if (!empty($first['pcs_per_ctn']))
                                <div class="product-ctn">{{ $first['pcs_per_ctn'] }} pcs/ctn</div>
                            @endif
                        </div>
                    </div>

                </a>
            @endforeach
        </div>

        <div class="text-center mt-4">
            <a href="/product" class="btn-outline-eco">View All Products</a>
        </div>

    </div>
</section>


@php
    $features = [
        ['icon' => 'bi-recycle',     'title' => '100% Recyclable',  'desc' => 'Designed to be fully recycled or composted at end of life.'],
        ['icon' => 'bi-flower1',     'title' => 'Plant-Based',       'desc' => 'Sourced from renewable corn starch, bagasse & kraft paper.'],
        ['icon' => 'bi-truck',       'title' => 'Fast Delivery',     'desc' => 'Same-week delivery across Malaysia for bulk orders.'],
        ['icon' => 'bi-patch-check', 'title' => 'Certified Quality', 'desc' => 'Food-safe and certified by leading eco-standards globally.'],
    ];
@endphp

<section class="features-row snap-section">
    @foreach ($features as $f)
        <div class="feat-cell">
            <div class="feat-icon"><i class="bi {{ $f['icon'] }}"></i></div>
            <div class="feat-title">{{ $f['title'] }}</div>
            <p class="feat-desc">{{ $f['desc'] }}</p>
        </div>
    @endforeach
</section>

@endsection


@push('scripts')
    @vite('resources/js/home.js')
@endpush