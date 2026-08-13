<?php

namespace App\Http\Controllers;

use App\Services\SupabaseService;
use Illuminate\Support\Facades\Cache; 
use Illuminate\Support\Collection;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __construct(protected SupabaseService $supabase) {}

    public function index(): View
    {
        $products = collect(Cache::remember('homepage_products', 300, fn() =>
            $this->supabase->getProducts(100)
        ));

        $categories = $this->supabase->getCategories();

        return view('homepage', compact('products', 'categories'));
    }
}