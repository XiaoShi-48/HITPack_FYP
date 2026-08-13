@extends('layouts.app')

@push('styles')
    @vite('resources/css/products.css')
@endpush

@section('content')

<div class="page-header">
    <div class="header-inner">
        <div class="header-label">Our catalogue</div>
        <h1 class="header-title">All <em>Products</em></h1>
        <p class="header-sub">Biodegradable, compostable, and 100% recyclable packaging for every need.</p>
    </div>
</div>

<div class="search-wrap">
    <form class="search-bar" method="GET" action="{{ route('product.index') }}">
        <span class="search-icon"><i class="bi bi-search"></i></span>
        <input class="search-input"
               type="text"
               name="q"
               value="{{ request('q') }}"
               placeholder="Search by name, code, or category…"
               autocomplete="off">
        <button type="submit" class="search-btn">Search</button>
    </form>
</div>

<div class="page-body">

    <aside class="sidebar">

        <div class="filter-header">
            <span class="filter-title">Filters</span>
            <a href="{{ route('product.index') }}" class="filter-reset">Clear all</a>
        </div>

        <form method="GET" action="{{ route('product.index') }}" id="filterForm">

            @if(request('q'))
                <input type="hidden" name="q" value="{{ request('q') }}">
            @endif

            <div class="filter-group">
                <div class="filter-group-label">Category</div>
                @php
                    $categoryConfig = [
                        'Cups'       => 'bi-cup-hot-fill',
                        'Containers' => 'bi-box-seam-fill',
                        'Utensils'   => 'bi-scissors',
                        'Carry Bags' => 'bi-bag-fill',
                        'Trays'      => 'bi-grid-fill',
                    ];
                @endphp
                @foreach($categoryConfig as $catName => $icon)
                    @php $checked = in_array($catName, (array) request('category', [])); @endphp
                    <label class="filter-option">
                        <div class="filter-option-left">
                            <div class="filter-cb {{ $checked ? 'checked' : '' }}"></div>
                            <input type="checkbox"
                                   name="category[]"
                                   value="{{ $catName }}"
                                   {{ $checked ? 'checked' : '' }}
                                   class="filter-hidden-cb"
                                   onchange="document.getElementById('filterForm').submit()">
                            <span class="filter-label">{{ $catName }}</span>
                        </div>
                        <span class="filter-count">{{ $categoryCounts[$catName] ?? 0 }}</span>
                    </label>
                @endforeach
            </div>

            <div class="filter-group">
                <div class="filter-group-label">Price (RM)</div>
                <div class="price-range">
                    <div class="price-inputs">
                        <input class="price-input" type="number" name="price_min"
                               value="{{ request('price_min') }}" placeholder="Min" min="0" step="0.01">
                        <span class="price-sep">—</span>
                        <input class="price-input" type="number" name="price_max"
                               value="{{ request('price_max') }}" placeholder="Max" min="0" step="0.01">
                    </div>
                    <button type="submit" class="price-apply">Apply</button>
                </div>
            </div>

        </form>
    </aside>

    <main class="main-content">

        <div class="results-bar">
            <span class="results-count">
                <strong>{{ $products->count() }}</strong> product{{ $products->count() !== 1 ? 's' : '' }}
            </span>
            <div class="sort-wrap">
                <span class="sort-label">Sort by</span>
                <select class="sort-select" onchange="this.form && this.form.submit()"
                        form="filterForm" name="sort">
                    <option value="default"    {{ request('sort') === 'default'    ? 'selected' : '' }}>Featured</option>
                    <option value="price-asc"  {{ request('sort') === 'price-asc'  ? 'selected' : '' }}>Price: Low → High</option>
                    <option value="price-desc" {{ request('sort') === 'price-desc' ? 'selected' : '' }}>Price: High → Low</option>
                    <option value="name-asc"   {{ request('sort') === 'name-asc'   ? 'selected' : '' }}>Name: A → Z</option>
                </select>
            </div>
        </div>

        @if(request()->hasAny(['q', 'category', 'price_min', 'price_max']))
        <div class="active-filters">
            @foreach((array) request('category', []) as $cat)
                @php
                    $remaining = array_values(array_diff((array) request('category', []), [$cat]));
                    $tagQuery  = array_merge(request()->except(['category', 'page']), $remaining ? ['category' => $remaining] : []);
                @endphp
                <span class="filter-tag">
                    {{ $cat }}
                    <a href="{{ route('product.index', $tagQuery) }}" class="filter-tag-remove">✕</a>
                </span>
            @endforeach

            @if(request('price_min') || request('price_max'))
                <span class="filter-tag">
                    RM{{ request('price_min', '0') }} — RM{{ request('price_max', '∞') }}
                    <a href="{{ request()->fullUrlWithoutQuery(['price_min', 'price_max']) }}" class="filter-tag-remove">✕</a>
                </span>
            @endif
            
            @if(request('q'))
                <span class="filter-tag">
                    "{{ request('q') }}"
                    <a href="{{ request()->fullUrlWithoutQuery(['q']) }}" class="filter-tag-remove">✕</a>
                </span>
            @endif
        </div>
        @endif

        @if(session('success'))
            <div class="alert-success">
                <i class="bi bi-check-circle"></i> {{ session('success') }}
            </div>
        @endif

        <div class="products-grid">
            @forelse($products as $product)
                <div class="product-card">
                    <a href="{{ route('product.show', $product['slug']) }}" class="product-card-link">
                    <div class="product-img-wrap">
                        @php
                            $stock = $product['stock_quantity'] ?? 0;
                        @endphp

                        @if(!empty($product['image']))
                            <img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" class="product-img">
                        @else
                            <div class="product-img-placeholder">📦</div>
                        @endif

                        @if(!empty($product['category']))
                            <div class="product-cat-badge">
                                {{ $product['category'] }}
                            </div>
                        @endif

                        @if($stock <= 0)
                            <div class="product-stock-badge out-stock">
                                OUT OF STOCK
                            </div>
                        @elseif($stock <= $lowStockThreshold)
                            <div class="product-stock-badge low-stock">
                                Only {{ $stock }} left
                            </div>
                        @endif
                    </div>
                        <div class="product-info">
                            <div class="product-code">{{ $product['code'] ?? '' }}</div>
                            <h4 class="product-name">{{ $product['name'] }}</h4>
                            <div class="product-footer">
                                <div class="product-price">RM {{ number_format($product['price'], 2) }}</div>
                                @if(!empty($product['pcs_per_ctn']))
                                    <div class="product-ctn">{{ $product['pcs_per_ctn'] }} pcs/ctn</div>
                                @endif
                            </div>
                        </div>
                    </a>

                    @php
                        $cart = session()->get('cart', []);
                        $inCart = isset($cart[$product['id']]);
                        $stock = $product['stock_quantity'] ?? 0;
                    @endphp

                    <div class="product-cart-area">

                        @if($stock <= 0)

                            <a href="{{ route('product.show', $product['slug']) }}" class="btn-view-product">
                                <i class="bi bi-eye"></i>
                                View Product
                            </a>

                        @elseif($inCart)

                            <a href="{{ route('cart.index') }}" class="btn-in-cart">
                                <i class="bi bi-cart-check"></i>
                                In Cart
                            </a>
                        @else
                            @guest
                                <button type="button"
                                        onclick="openLoginModal()"
                                        class="btn-add-cart">
                                    <i class="bi bi-cart-plus"></i>
                                    Add to Cart
                                </button>
                            @else

                                <form action="{{ route('cart.add') }}" method="POST" class="add-to-cart-form">
                                    @csrf

                                    <input type="hidden" name="id" value="{{ $product['id'] }}">
                                    <input type="hidden" name="name" value="{{ $product['name'] }}">
                                    <input type="hidden" name="code" value="{{ $product['code'] ?? '' }}">
                                    <input type="hidden" name="category" value="{{ $product['category'] ?? '' }}">
                                    <input type="hidden" name="price" value="{{ $product['price'] }}">
                                    <input type="hidden" name="image" value="{{ $product['image'] ?? '' }}">

                                    <button type="submit" class="btn-add-cart">
                                        <i class="bi bi-cart-plus"></i>
                                        Add to Cart
                                    </button>
                                </form>
                            @endguest
                        @endif
                    </div>
                </div>
            @empty
                <div class="empty-state">
                    <div class="empty-icon">🌿</div>
                    <div class="empty-text">No products found</div>
                    <p class="empty-sub">Try adjusting your filters or search term.</p>
                </div>
            @endforelse
        </div>

        <div class="pagination-wrap">
            @if($page > 1)
                <a href="{{ request()->fullUrlWithQuery(['page' => $page - 1]) }}" class="pg-item">‹</a>
            @else
                <span class="pg-item disabled">‹</span>
            @endif

            @for($i = 1; $i <= $totalPages; $i++)
                @if($i == $page)
                    <span class="pg-item active">{{ $i }}</span>
                @elseif($i == 1 || $i == $totalPages || abs($i - $page) <= 1)
                    <a href="{{ request()->fullUrlWithQuery(['page' => $i]) }}" class="pg-item">{{ $i }}</a>
                @elseif(abs($i - $page) == 2)
                    <span class="pg-dots">…</span>
                @endif
            @endfor

            @if($page < $totalPages)
                <a href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}" class="pg-item">›</a>
            @else
                <span class="pg-item disabled">›</span>
            @endif

        </div>

    </main>
</div>

@endsection

@push('scripts')
    <script>
    document.querySelectorAll('.filter-hidden-cb').forEach(cb => {
        cb.addEventListener('change', () => {
            const visual = cb.closest('.filter-option-left').querySelector('.filter-cb');
            visual.classList.toggle('checked', cb.checked);
        });
    });
    </script>
@endpush