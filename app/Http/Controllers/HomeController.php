<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Category;
use App\Models\Brand;
use App\Models\Product;

class HomeController extends Controller
{
    public function index()
    {
        $activeProducts = ['products' => fn ($query) => $query->where('status', 'active')];
        $categories = Category::withCount($activeProducts)->get();
        $brands = Brand::withCount($activeProducts)->get();
        $featuredProducts = Product::where('status', 'active')->with('primaryImage')->latest()->limit(8)->get();
        
        return view('home', compact('categories', 'brands', 'featuredProducts'));
    }
}
