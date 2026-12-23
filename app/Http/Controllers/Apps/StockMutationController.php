<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Queries\StockMutations\StockMutationQuery;
use App\Services\OutletAccessService;
use App\Support\Appearance\Appearance;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StockMutationController extends Controller
{
    public function __construct(
        protected readonly OutletAccessService $outletAccessService,
        protected readonly StockMutationQuery $stockMutationQuery,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'product_id' => $request->input('product_id'),
            'mutation_type' => $request->input('mutation_type'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
            'warehouse_id' => $request->input('warehouse_id'),
        ];

        $stockMutations = $this->stockMutationQuery
            ->paginate($request->user(), $filters, $this->perPage());

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/StockMutations/Index'), [
            'stockMutations' => $stockMutations,
            'products' => Product::query()->orderBy('title')->get(['id', 'title', 'barcode', 'sku']),
            'warehouses' => $warehouses=$this->outletAccessService->warehousesFor($request->user()),'existencias'=>Product::query()->with(['brand:id,name','warehouses'=>fn($q)=>$q->whereIn('warehouses.id',$warehouses->pluck('id'))])->when($request->input('search'),fn($q,$v)=>app(\App\Services\ProductSearchService::class)->apply($q,$v))->orderBy('title')->paginate(25)->through(fn($prod)=>['id'=>$prod->id,'title'=>$prod->title,'sku'=>$prod->sku,'barcode'=>$prod->barcode,'brand'=>$prod->brand?->name,'by_warehouse'=>$warehouses->mapWithKeys(fn($w)=>[$w->id=>(int)($prod->warehouses->firstWhere('id',$w->id)?->pivot->stock??0)]),'total'=>(int)$prod->warehouses->sum(fn($w)=>(int)$w->pivot->stock),'global_legacy'=>(int)$prod->stock]),'search'=>$request->input('search',''),
            'filters' => $filters,
        ]);
    }
}
