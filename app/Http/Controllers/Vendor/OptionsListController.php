<?php

namespace App\Http\Controllers\Vendor;

use App\Models\OptionsList;
use App\Models\Category;
use App\Services\OptionAddonAssignment;
use App\Models\AddOn;
use App\Models\Translation;
use Illuminate\Http\Request;
use App\CentralLogics\Helpers;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Brian2694\Toastr\Facades\Toastr;

class OptionsListController extends Controller
{
    public function bulkAddon()
    {
        $addons = AddOn::orderBy('name')->get(['id', 'name', 'status']);
        $options = OptionsList::orderBy('name')->get(['id', 'name', 'status']);
        $categories = Category::orderBy('name')->get(['id', 'name', 'parent_id'])->keyBy('id');
        $links = DB::table('food_option_addons')->get(['option_list_id', 'addon_id'])
            ->groupBy('option_list_id')->map(fn ($rows) => $rows->pluck('addon_id')->map(fn ($id) => (int) $id));
        $usage = DB::table('variation_options as vo')
            ->join('food as f', 'f.id', '=', 'vo.food_id')
            ->join('variations as v', 'v.id', '=', 'vo.variation_id')
            ->whereNotNull('vo.options_list_id')
            ->get(['vo.options_list_id', 'f.category_id', 'f.name', 'v.link_addons'])
            ->groupBy('options_list_id');

        return view('vendor-views.options-list.bulk-addon', compact('addons', 'options', 'categories', 'links', 'usage'));
    }

    public function assignAddon(Request $request, OptionAddonAssignment $assignment)
    {
        $request->validate([
            'option_ids' => 'required|string|json',
            'operation' => 'sometimes|required|in:assign,remove',
            'confirm_remove' => 'required_if:operation,remove|in:1',
        ]);
        $data = validator([
            'addon_id' => $request->input('addon_id'),
            'ids' => json_decode($request->input('option_ids'), true),
        ], [
            'addon_id' => 'required|integer|min:1',
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|min:1|distinct',
        ])->validate();

        $operation = $request->input('operation', 'assign');
        if ($operation === 'remove') {
            $count = $assignment->remove((int) $data['addon_id'], $data['ids']);
            Toastr::success(translate('Option links removed') . ': ' . $count);
        } else {
            $count = $assignment->assign((int) $data['addon_id'], $data['ids']);
            Toastr::success(translate('New option links') . ': ' . $count);
        }
        return redirect()->route('vendor.options-list.bulk-addon', [
            'addon_id' => $data['addon_id'], 'operation' => $operation,
        ]);
    }

    public function index(Request $request)
    {
        $key = $request->filled('search')
            ? explode(' ', strtolower($request->input('search')))
            : null;

        $options = OptionsList::orderBy('name')
            ->when($key, function ($query) use ($key) {
                $query->where(function ($q) use ($key) {
                    foreach ($key as $value) {
                        $q->whereRaw('LOWER(name) LIKE ?', ["%{$value}%"]);
                    }
                });
            })
            ->paginate(100);
        // Use the same add-on scope as the vendor Add-ons screen. The
        // restaurant scope is not enabled on AddOn, and filtering here by a
        // branch restaurant id can hide otherwise valid add-ons.
        $addons = AddOn::orderBy('name')->get();

        return view('vendor-views.options-list.index', compact('options', 'addons'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|array',
            'name.*' => 'max:191',
            'price' => 'nullable|numeric|min:0|max:999999999999.99',
        ], [
            'name.required' => translate('messages.Name is required!'),
        ]);

        $maxId = OptionsList::max('id') ?? 0;
        $newId = $maxId + 1;
        $option = new OptionsList();
        $option->id = $newId;
        $option->name = $request->name[array_search('default', $request->lang)];
        $option->price = $request->price ?? 0;
        $option->save();
        $option->addons()->sync($this->validAddonIds($request->input('addon_ids', [])));
        Helpers::add_or_update_translations($request, 'name', 'name', 'OptionsList', $option->id, $option->name);

        Toastr::success(translate('messages.option_added_successfully'));
        return back();
    }

    public function edit($id)
    {
        $option = OptionsList::withoutGlobalScope('translate')->findOrFail($id);
        $addons = AddOn::orderBy('name')->get();

        return view('vendor-views.options-list.edit', compact('option', 'addons'));
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'name' => 'required|array',
            'name.*' => 'max:191',
            'price' => 'nullable|numeric|min:0|max:999999999999.99',
        ], [
            'name.required' => translate('messages.Name is required!'),
        ]);

        $option = OptionsList::find($id);
        $option->name = $request->name[array_search('default', $request->lang)];
        $option->price = $request->price ?? 0;
        $option->save();
        $option->addons()->sync($this->validAddonIds($request->input('addon_ids', [])));
        Helpers::add_or_update_translations($request, 'name', 'name', 'OptionsList', $option->id, $option->name);
        Toastr::success(translate('messages.option_updated_successfully'));
        return redirect(route('vendor.options-list.add-new'));
    }

    public function delete(Request $request)
    {
        $option = OptionsList::findOrFail($request->id);
        
        if(DB::table('VW_REST_OPTIONS_ORDERS')->where('options_list_id', $request->id)->exists()){
            Toastr::warning(translate('messages.option_cannot_be_deleted_because_it_is_associated_with_orders'));
            return back();
        }

        DB::table('options_list_addons')->where('options_list_id', $request->id)->delete();
        DB::table('food_option_addons')->where('option_list_id', $request->id)->delete();
        $option->delete();
        Toastr::success(translate('messages.option_deleted_successfully'));
        return back();
    }

    public function status(Request $request)
    {
        $option = OptionsList::find($request->id);
        $option->status = $request->status;
        $option->save();
        Toastr::success(translate('messages.option_status_updated_successfully'));
        return back();
    }

    private function validAddonIds($addonIds): array
    {
        return AddOn::whereIn('id', collect(is_array($addonIds) ? $addonIds : [$addonIds])
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
