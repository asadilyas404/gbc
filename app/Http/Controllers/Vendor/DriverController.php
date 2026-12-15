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
        $userId = (int) auth('vendor_employee')->id();
        $restaurantId = (int) Helpers::get_restaurant_id();
        $orders = DriverDesk::myOrders($userId, $restaurantId);
        $duty = DB::table('driver_availability')->where('user_id', $userId)->first();
        $lastBack = $duty->last_back_at ?? null;
        $openTrip = $orders->filter(function (Order $order) use ($lastBack) {
            return DriverDesk::inOpenTrip($order->driver_picked_at, $lastBack);
        });
        $canReturn = $openTrip->isNotEmpty() && $openTrip->every(function (Order $order) {
            return $order->driver_handed_at !== null;
        });

        return view('vendor-views.driver.index', [
            'orders' => $orders,
            'available' => $duty && strtoupper(trim((string) $duty->available)) === 'Y',
            'busy' => $openTrip->isNotEmpty(),
            'canReturn' => $canReturn,
            'canAct' => !CallCenter::branchSyncsToLive(),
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
        Toastr::success($request->boolean('available') ? 'You are available for orders.' : 'You are not available for new orders.');

        return back();
    }

    public function choices($id)
    {
        if (!CallCenter::canSeeBranchInbox()) {
            abort(403);
        }

        $order = $this->branchOrder($id);
        if ($order->order_type !== 'delivery' || $order->driver_picked_at) {
            abort(404);
        }

        return view('vendor-views.driver._assign', [
            'order' => $order,
            'drivers' => DriverDesk::onDuty(DriverDesk::fleetBranch($order)),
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
            Toastr::error($message);
        } else {
            Toastr::success('Driver assigned.');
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
            Toastr::error($message);
        } else {
            Toastr::success('Order picked up.');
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
            Toastr::error($message);
        } else {
            Toastr::success('Order handed over.');
        }

        return back();
    }

    public function back()
    {
        $this->assertDriver();
        $this->assertLiveDesk();
        $message = DriverDesk::back((int) auth('vendor_employee')->id(), (int) Helpers::get_restaurant_id());
        if ($message !== '') {
            Toastr::error($message);
        } else {
            Toastr::success('You are back at the branch.');
        }

        return back();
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
