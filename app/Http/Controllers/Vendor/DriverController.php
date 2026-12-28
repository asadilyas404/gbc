<?php

namespace App\Http\Controllers\Vendor;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\CallCenter;
use App\Services\DriverDesk;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DriverController extends Controller
{
    public function index()
    {
        $this->assertDriver();

        return view('vendor-views.driver.index', $this->deskState());
    }

    public function feed()
    {
        $this->assertDriver();
        $state = $this->deskState();

        return response()->json([
            'html' => view('vendor-views.driver._orders', $state)->render(),
            'delivered_html' => view('vendor-views.driver._delivered', $state)->render(),
            'ids' => $state['orders']->pluck('id')->map(function ($id) {
                return (string) $id;
            })->values(),
            'stamp' => $state['stamp'],
            'count' => $state['orders']->count(),
            'delivered_count' => $state['delivered']->count(),
            'can_return' => $state['canReturn'],
            'busy' => $state['busy'],
            'available' => $state['available'],
        ]);
    }

    public function availability(Request $request)
    {
        $this->assertDriver();
        $this->assertLiveDesk();
        DriverDesk::setAvailability(
            (int) auth('vendor_employee')->id(),
            (int) Helpers::get_restaurant_id(),
            $request->boolean('available')
        );
        Toastr::success($request->boolean('available') ? translate('You are available for orders.') : translate('You are not available for new orders.'));

        return back();
    }

    public function choices($id)
    {
        if (!CallCenter::canSeeBranchInbox()) {
            abort(403);
        }

        $order = $this->branchOrder($id);
        if ($order->order_type !== 'delivery' || in_array($order->order_status, ['canceled', 'failed', 'refunded'], true)) {
            abort(404);
        }

        return view('vendor-views.driver._assign', [
            'order' => $order,
            'drivers' => $order->driver_picked_at ? [] : DriverDesk::onDuty(DriverDesk::fleetBranch($order)),
            'assignedName' => DriverDesk::driverName($order->driver_employee_id ? (int) $order->driver_employee_id : null),
        ]);
    }

    public function assign(Request $request, $id)
    {
        if (!CallCenter::canSeeBranchInbox()) {
            abort(403);
        }

        $request->validate(['driver_id' => 'required|integer']);
        $order = $this->branchOrder($id);
        $message = DriverDesk::assign($order, (int) $request->input('driver_id'), $this->actorId());
        if ($message !== '') {
            Toastr::error(translate($message));
        } else {
            Toastr::success(translate('Driver assigned.'));
        }

        return back();
    }

    public function pickUp($id)
    {
        $this->assertDriver();
        $this->assertLiveDesk();
        $order = $this->branchOrder($id);
        $message = DriverDesk::pickUp($order, (int) auth('vendor_employee')->id());
        if ($message !== '') {
            Toastr::error(translate($message));
        } else {
            Toastr::success(translate('Order picked up.'));
        }

        return back();
    }

    public function handOver($id)
    {
        $this->assertDriver();
        $this->assertLiveDesk();
        $order = $this->branchOrder($id);
        $message = DriverDesk::handOver($order, (int) auth('vendor_employee')->id());
        if ($message !== '') {
            Toastr::error(translate($message));
        } else {
            Toastr::success(translate('Order handed over.'));
        }

        return back();
    }

    public function back()
    {
        $this->assertDriver();
        $this->assertLiveDesk();
        $message = DriverDesk::back((int) auth('vendor_employee')->id(), (int) Helpers::get_restaurant_id());
        if ($message !== '') {
            Toastr::error(translate($message));
        } else {
            Toastr::success(translate('You are back at the branch.'));
        }

        return back();
    }

    private function deskState(): array
    {
        $userId = (int) auth('vendor_employee')->id();
        $restaurantId = (int) Helpers::get_restaurant_id();
        $orders = DriverDesk::myOrders($userId, $restaurantId);
        $delivered = DriverDesk::deliveredOrders($userId, $restaurantId);
        $duty = DB::table('driver_availability')->where('user_id', $userId)->first();
        $lastBack = $duty->last_back_at ?? null;
        $openTrip = $orders->filter(function (Order $order) use ($lastBack) {
            return DriverDesk::inOpenTrip($order->driver_picked_at, $lastBack);
        });
        $canReturn = $openTrip->isNotEmpty() && $openTrip->every(function (Order $order) {
            return $order->driver_handed_at !== null;
        });
        $stamp = $orders->map(function (Order $order) {
            return DriverDesk::orderStamp($order);
        })->implode(',');

        return [
            'orders' => $orders,
            'delivered' => $delivered,
            'available' => $duty && strtoupper(trim((string) $duty->available)) === 'Y',
            'busy' => $openTrip->isNotEmpty(),
            'canReturn' => $canReturn,
            'canAct' => !CallCenter::branchSyncsToLive(),
            'stamp' => $stamp,
        ];
    }

    private function assertDriver(): void
    {
        if (!DriverDesk::isDriver()) {
            abort(403);
        }
    }

    private function assertLiveDesk(): void
    {
        if (CallCenter::branchSyncsToLive()) {
            abort(403);
        }
    }

    private function branchOrder($id): Order
    {
        $order = Order::query()
            ->where('restaurant_id', Helpers::get_restaurant_id())
            ->whereKey($id)
            ->first();
        if (!$order) {
            abort(404);
        }

        return $order;
    }

    private function actorId(): int
    {
        return (int) (auth('vendor_employee')->id() ?: auth('vendor')->id());
    }
}
