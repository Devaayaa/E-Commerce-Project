<?php

namespace App\Http\Controllers;

use App\Models\Courier;
use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SellerController extends Controller
{
    public function dashboard()
    {
        $seller = $this->seller();

        $stats = [
            'revenue' => (float) $seller->orders()->where('status', Order::STATUS_DELIVERED)->sum('total'),
            'new_orders' => $seller->orders()->where('status', Order::STATUS_PENDING)->count(),
            'in_process' => $seller->orders()->whereIn('status', [Order::STATUS_CONFIRMED, Order::STATUS_SHIPPED])->count(),
            'products' => $seller->products()->count(),
        ];

        $products = $seller->products()->latest()->get();
        $orders = $seller->orders()->with(['items', 'courier.user'])->latest()->take(30)->get();

        // Grafik: 10 produk terlaris dari pesanan yang sudah selesai (delivered)
        $salesChart = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.seller_id', $seller->id)
            ->where('orders.status', Order::STATUS_DELIVERED)
            ->select(
                'order_items.product_name',
                DB::raw('SUM(order_items.quantity) as total_sold'),
                DB::raw('SUM(order_items.price * order_items.quantity) as total_revenue')
            )
            ->groupBy('order_items.product_name')
            ->orderByDesc('total_sold')
            ->limit(10)
            ->get();

        return view('layouts.seller.dashboard', compact('seller', 'stats', 'products', 'orders', 'salesChart'));
    }

    public function storeProduct(Request $request)
    {
        $seller = $this->seller();
        $data = $this->validateProduct($request);

        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')->store('products', 'public');
        }

        $seller->products()->create($data);

        return back()->with('success', 'Product successfully added.');
    }

    public function updateProduct(Request $request, Product $product)
    {
        $this->authorizeProduct($product);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'stock' => ['sometimes', 'required', 'integer', 'min:0'],
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        if ($request->hasFile('image')) {
            // Hapus file lama hanya jika berupa file upload lokal (bukan URL eksternal)
            if ($product->image && ! preg_match('#^(https?:)?/#', $product->image)) {
                Storage::disk('public')->delete($product->image);
            }

            $data['image'] = $request->file('image')->store('products', 'public');
        } else {
            unset($data['image']);
        }

        $product->update($data);

        return back()->with('success', 'Product updated.');
    }

    public function destroyProduct(Product $product)
    {
        $this->authorizeProduct($product);

        if ($product->image && ! preg_match('#^(https?:)?/#', $product->image)) {
            Storage::disk('public')->delete($product->image);
        }

        $product->delete(); // order_items.product_id otomatis NULL, riwayat tetap aman

        return back()->with('success', 'Product deleted.');
    }

    /** Konfirmasi / batalkan pesanan masuk. Saat dikonfirmasi, kurir ditugaskan otomatis. */
    public function updateOrder(Request $request, Order $order)
    {
        $seller = $this->seller();
        abort_unless($order->seller_id === $seller->id, 403);

        $action = $request->validate(['action' => ['required', Rule::in(['confirm', 'cancel'])]])['action'];

        if ($action === 'confirm') {
            if ($order->status !== Order::STATUS_PENDING) {
                return back()->with('error', 'Only orders with a "pending" status can be confirmed.');
            }

            $courier = Courier::findBestFor($seller->latitude, $seller->longitude);
            $order->update([
                'status' => Order::STATUS_CONFIRMED,
                'courier_id' => $courier?->id,
            ]);

            return back()->with('success', $courier
                ? "Order {$order->order_number} has been confirmed and assigned to a courier."
                : "Order {$order->order_number} is confirmed. No courier is available yet — an admin will assign a courier..");
        }

        if (! $order->cancelAndRestock()) {
            return back()->with('error', 'This order can no longer be cancelled..');
        }

        return back()->with('success', "Order {$order->order_number} has been cancelled and the stock has been returned.");
    }

    private function seller(): Seller
    {
        $seller = auth()->user()->seller;
        abort_unless($seller, 403, 'Your account does not yet have a store. Please contact the admin..');
        abort_if($seller->status === 'suspended', 403, 'Your store is suspended.');

        return $seller;
    }

    private function authorizeProduct(Product $product): void
    {
        abort_unless($product->seller_id === $this->seller()->id, 403);
    }

    private function validateProduct(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['required', Rule::in(Product::CATEGORIES)],
            'emoji' => ['nullable', 'string', 'max:16'],
            'price' => ['required', 'numeric', 'min:0'],
            'original_price' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'integer', 'between:0,90'],
            'stock' => ['required', 'integer', 'min:0'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
    }
}
