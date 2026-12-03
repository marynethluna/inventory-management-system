<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BorrowResource;
use App\Http\Resources\ItemResource;
use App\Http\Resources\TransactionResource;
use App\Models\ActivityLog;
use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Item;
use App\Models\StockTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DashboardController extends Controller
{
    public function index()
    {
        Gate::authorize('dashboard:read');
        $now = now();
        $startOfMonth = $now->copy()->startOfMonth();
        $startOfWindow = $now->copy()->subDays(6)->startOfDay();
        $canReadTransactions = Gate::allows('transactions:read');
        $canReadBorrows = Gate::allows('borrows:read');

        $activeItems = Item::where('is_active', true);
        $totalItems = (clone $activeItems)->count();
        $totalAvailableStocks = (int) (clone $activeItems)->sum('quantity');
        $lowStockCount = (clone $activeItems)->where('quantity', '>', 0)->whereColumn('quantity', '<=', 'minimum_stock')->count();
        $outOfStockCount = (clone $activeItems)->where('quantity', 0)->count();
        $inStockCount = (clone $activeItems)->whereColumn('quantity', '>', 'minimum_stock')->count();

        // Category breakdown
        $categoryRows = Category::withCount(['items' => fn ($q) => $q->where('is_active', true)])
            ->withSum(['items' => fn ($q) => $q->where('is_active', true)], 'quantity')
            ->get()
            ->sortByDesc('items_sum_quantity')
            ->values();

        $catTotal = max(1, (int) $categoryRows->sum('items_sum_quantity'));
        $categories = $categoryRows->map(function ($cat) use ($catTotal) {
            $qty = (int) ($cat->items_sum_quantity ?? 0);
            $low = Item::where('is_active', true)->where('category_id', $cat->id)->whereColumn('quantity', '<=', 'minimum_stock')->count();

            return [
                'name' => $cat->name,
                'items' => (int) $cat->items_count,
                'quantity' => $qty,
                'lowStock' => $low,
                'percent' => (int) round(($qty / $catTotal) * 100),
            ];
        });

        // 7-day stock movement chart
        $movementRows = StockTransaction::where('date', '>=', $startOfWindow)
            ->selectRaw('DATE(date) as day, type, SUM(quantity) as quantity')
            ->groupBy('day', 'type')
            ->get();

        $typeMap = [
            'Stock In' => 'stockIn',
            'Stock Out' => 'stockOut',
            'Borrowed' => 'borrowed',
            'Returned' => 'returned',
            'Adjustment' => 'adjustment',
        ];
        $movementByDay = [];
        foreach ($movementRows as $row) {
            $key = $typeMap[$row->type] ?? null;
            if ($key) {
                $movementByDay[$row->day][$key] = (int) $row->quantity;
            }
        }

        $movement = [];
        for ($i = 0; $i < 7; $i++) {
            $dayKey = $startOfWindow->copy()->addDays($i)->toDateString();
            $movement[] = [
                'date' => $dayKey,
                'stockIn' => $movementByDay[$dayKey]['stockIn'] ?? 0,
                'stockOut' => $movementByDay[$dayKey]['stockOut'] ?? 0,
                'borrowed' => $canReadBorrows ? ($movementByDay[$dayKey]['borrowed'] ?? 0) : null,
                'returned' => $canReadBorrows ? ($movementByDay[$dayKey]['returned'] ?? 0) : null,
                'adjustment' => $movementByDay[$dayKey]['adjustment'] ?? 0,
            ];
        }

        // Monthly stats
        $monthRows = StockTransaction::where('date', '>=', $startOfMonth)
            ->selectRaw('type, SUM(quantity) as quantity, COUNT(*) as count')
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        $activeBorrowQuery = BorrowRecord::where('status', 'Borrowed');
        $activeBorrowRecords = $canReadBorrows ? (clone $activeBorrowQuery)->count() : null;
        $totalBorrowedItems = $canReadBorrows ? (int) (clone $activeBorrowQuery)->sum('quantity') : null;
        $overdueBorrows = $canReadBorrows
            ? (clone $activeBorrowQuery)->where('expected_return_date', '<', $now)->count()
            : null;

        $recentTransactions = $canReadTransactions
            ? StockTransaction::with(['item', 'recorder'])->orderByDesc('date')->orderByDesc('id')->limit(6)->get()
            : collect();
        $recentActivities = Gate::allows('logs:read')
            ? ActivityLog::orderByDesc('created_at')->orderByDesc('id')->limit(6)->get()->map(fn ($log) => [
                'id' => (string) $log->id,
                'actorName' => $log->actor_name,
                'actorUsername' => $log->actor_username,
                'actorRole' => $log->actor_role,
                'action' => $log->action,
                'entityType' => $log->entity_type,
                'entityId' => $log->entity_id,
                'entityLabel' => $log->entity_label,
                'details' => $log->details,
                'createdAt' => $log->created_at?->toISOString(),
            ])
            : collect();

        $lowStockItems = Item::with('category')
            ->where('is_active', true)
            ->whereColumn('quantity', '<=', 'minimum_stock')
            ->orderBy('quantity')
            ->limit(8)
            ->get();

        $activeBorrows = $canReadBorrows
            ? BorrowRecord::with('item')
                ->where('status', 'Borrowed')
                ->orderBy('expected_return_date')
                ->limit(5)
                ->get()
            : collect();

        return response()->json([
            'generatedAt' => $now->toISOString(),
            'stats' => [
                'totalItems' => $totalItems,
                'totalAvailableStocks' => $totalAvailableStocks,
                'lowStockItems' => $lowStockCount,
                'outOfStockItems' => $outOfStockCount,
                'inStockItems' => $inStockCount,
                'totalBorrowedItems' => $totalBorrowedItems,
                'activeBorrowRecords' => $activeBorrowRecords,
                'overdueBorrows' => $overdueBorrows,
                'totalCategories' => $categories->count(),
                'stockInThisMonth' => (int) ($monthRows['Stock In']->quantity ?? 0),
                'stockOutThisMonth' => (int) ($monthRows['Stock Out']->quantity ?? 0),
                'borrowedThisMonth' => $canReadBorrows ? (int) ($monthRows['Borrowed']->quantity ?? 0) : null,
                'returnedThisMonth' => $canReadBorrows ? (int) ($monthRows['Returned']->quantity ?? 0) : null,
                'transactionsThisMonth' => $canReadTransactions ? (int) $monthRows->sum('count') : null,
            ],
            'categories' => $categories,
            'movement' => $movement,
            'recentTransactions' => TransactionResource::collection($recentTransactions),
            'recentActivities' => $recentActivities,
            'lowStockItems' => ItemResource::collection($lowStockItems),
            'activeBorrows' => BorrowResource::collection($activeBorrows),
        ]);
    }

    public function notifications(Request $request)
    {
        Gate::authorize('dashboard:read');
        $now = now();

        $lowStock = Item::with('category')
            ->where('is_active', true)
            ->where('quantity', '>', 0)
            ->whereColumn('quantity', '<=', 'minimum_stock')
            ->orderBy('quantity')
            ->limit(6)
            ->get();

        $outOfStock = Item::with('category')
            ->where('is_active', true)
            ->where('quantity', 0)
            ->limit(6)
            ->get();

        $overdue = Gate::allows('borrows:read')
            ? BorrowRecord::with('item')
                ->where('status', 'Borrowed')
                ->where('expected_return_date', '<', $now)
                ->orderBy('expected_return_date')
                ->limit(5)
                ->get()
                ->map(fn (BorrowRecord $borrow) => [
                    'id' => (string) $borrow->id,
                    'reference' => $borrow->reference,
                    'borrowerName' => $borrow->borrower_name,
                    'itemName' => $borrow->item?->name ?? 'Item',
                    'quantity' => $borrow->quantity,
                    'expectedReturnDate' => $borrow->expected_return_date?->toISOString(),
                    'overdueDays' => $borrow->overdue_days,
                ])
            : collect();

        $readKeys = DB::table('notification_reads')
            ->where('user_id', $request->user()->id)
            ->pluck('notification_key')
            ->all();
        $readKeys = array_fill_keys($readKeys, true);

        $lowStockNotifications = $lowStock->map(function (Item $item) use ($readKeys) {
            $key = "low_stock:{$item->id}";

            return array_merge((new ItemResource($item))->resolve(), [
                'isRead' => isset($readKeys[$key]),
            ]);
        });
        $outOfStockNotifications = $outOfStock->map(function (Item $item) use ($readKeys) {
            $key = "out_of_stock:{$item->id}";

            return array_merge((new ItemResource($item))->resolve(), [
                'isRead' => isset($readKeys[$key]),
            ]);
        });
        $overdueNotifications = $overdue->map(function (array $borrow) use ($readKeys) {
            $key = "overdue_borrow:{$borrow['id']}";

            return array_merge($borrow, [
                'isRead' => isset($readKeys[$key]),
            ]);
        });

        return response()->json([
            'lowStock' => $lowStockNotifications,
            'outOfStock' => $outOfStockNotifications,
            'overdueBorrows' => $overdueNotifications,
            'total' => $lowStockNotifications->count() + $outOfStockNotifications->count() + $overdueNotifications->count(),
            'unreadTotal' => $lowStockNotifications->where('isRead', false)->count()
                + $outOfStockNotifications->where('isRead', false)->count()
                + $overdueNotifications->where('isRead', false)->count(),
        ]);
    }

    public function markNotificationRead(Request $request)
    {
        Gate::authorize('dashboard:read');

        $data = $request->validate([
            'type' => ['required', 'in:low_stock,out_of_stock,overdue_borrow'],
            'id' => ['required', 'integer', 'min:1'],
        ]);
        $id = (int) $data['id'];

        if ($data['type'] === 'low_stock') {
            $isActiveNotification = Item::whereKey($id)
                ->where('is_active', true)
                ->where('quantity', '>', 0)
                ->whereColumn('quantity', '<=', 'minimum_stock')
                ->exists();
        } elseif ($data['type'] === 'out_of_stock') {
            $isActiveNotification = Item::whereKey($id)
                ->where('is_active', true)
                ->where('quantity', 0)
                ->exists();
        } else {
            Gate::authorize('borrows:read');

            $isActiveNotification = BorrowRecord::whereKey($id)
                ->where('status', 'Borrowed')
                ->where('expected_return_date', '<', now())
                ->exists();
        }

        abort_unless($isActiveNotification, 404);

        $now = now();
        DB::table('notification_reads')->upsert([[
            'user_id' => $request->user()->id,
            'notification_key' => "{$data['type']}:{$id}",
            'read_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'notification_key'], ['read_at', 'updated_at']);

        return response()->json(['isRead' => true]);
    }

    public function markAllNotificationsRead(Request $request)
    {
        Gate::authorize('dashboard:read');

        $notificationKeys = Item::where('is_active', true)
            ->where('quantity', '>', 0)
            ->whereColumn('quantity', '<=', 'minimum_stock')
            ->orderBy('quantity')
            ->limit(6)
            ->pluck('id')
            ->map(fn ($id): string => "low_stock:{$id}")
            ->concat(
                Item::where('is_active', true)
                    ->where('quantity', 0)
                    ->limit(6)
                    ->pluck('id')
                    ->map(fn ($id): string => "out_of_stock:{$id}")
            );

        if (Gate::allows('borrows:read')) {
            $notificationKeys = $notificationKeys->concat(
                BorrowRecord::where('status', 'Borrowed')
                    ->where('expected_return_date', '<', now())
                    ->orderBy('expected_return_date')
                    ->limit(5)
                    ->pluck('id')
                    ->map(fn ($id): string => "overdue_borrow:{$id}")
            );
        }

        $now = now();
        $rows = $notificationKeys->map(fn (string $key): array => [
            'user_id' => $request->user()->id,
            'notification_key' => $key,
            'read_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        if ($rows !== []) {
            DB::table('notification_reads')->upsert(
                $rows,
                ['user_id', 'notification_key'],
                ['read_at', 'updated_at']
            );
        }

        return response()->json(['markedCount' => count($rows)]);
    }
}
