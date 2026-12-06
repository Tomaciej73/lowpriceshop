<?php

namespace App\Filament\Resources\ProductResource\Api\Handlers;

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Api\Requests\CreateProductRequest;
use App\Filament\Resources\ProductResource\Api\Transformers\ProductTransformer;
use App\Models\Url;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Rupadana\ApiService\Http\Handlers;

#[Group(ProductResource::API_GROUP)]
class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = ProductResource::class;

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create Product
     *
     * @return JsonResponse
     */
    public function handler(CreateProductRequest $request)
    {
        $values = $request->validated();

        $urlModel = Url::createFromUrl(
            url: data_get($values, 'url'),
            productId: data_get($values, 'product_id'),
            userId: auth()->id(),
            createStore: data_get($values, 'create_store', false),
            variant: data_get($values, 'variant'),
        );

        if ($urlModel) {
            // These settings apply to a new product after the first reading.
            $thresholds = Arr::only($values, ['notify_price', 'notify_price_currency', 'ignore_price_below', 'ignore_price_above', 'price_range_currency']);
            if ($thresholds !== [] && blank(data_get($values, 'product_id'))) {
                $urlModel->product->update($thresholds);
            }

            return response()->json([
                'data' => new ProductTransformer($urlModel->product),
                'message' => 'Product created',
            ], 201);
        }

        return response()->json([
                'message' => __('Unable to create product, check the logs'),
        ], 422);
    }
}
