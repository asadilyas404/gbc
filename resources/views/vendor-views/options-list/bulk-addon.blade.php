@extends('layouts.vendor.app')
@section('title', translate('Assign add-on to options'))

@section('content')
<div class="content container-fluid">
    <div class="page-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <h1 class="page-header-title">{{ translate('Assign add-on to options') }}</h1>
        <a href="{{ route('vendor.options-list.add-new') }}">{{ translate('Food options') }}</a>
    </div>
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif
    <form id="bulk-assignment" method="post" action="{{ route('vendor.options-list.assign-addon') }}" class="card">
        @csrf
        <input type="hidden" name="option_ids" id="option-ids">
        <div class="card-body">
            <div class="row">
                <div class="form-group col-md-4">
                    <label for="bulk-addon">{{ translate('Add-on') }}</label>
                    <select id="bulk-addon" name="addon_id" class="form-control" required>
                        <option value="">{{ translate('Choose an add-on') }}</option>
                        @foreach ($addons as $addon)
                            <option value="{{ $addon->id }}" {{ old('addon_id', request('addon_id')) == $addon->id ? 'selected' : '' }}>
                                {{ $addon->name }} (#{{ $addon->id }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-4">
                    <label for="bulk-category">{{ translate('Category') }}</label>
                    <select id="bulk-category" class="form-control">
                        <option value="">{{ translate('All categories') }}</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" data-parent="{{ $category->parent_id }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-4">
                    <label for="bulk-search">{{ translate('Search options') }}</label>
                    <input type="search" class="form-control" id="bulk-search" placeholder="{{ translate('Option name or ID') }}">
                </div>
            </div>
            <p class="text-muted mb-2">{{ translate('Existing links are kept. Only variations with Link Addons enabled show these add-ons in POS.') }}</p>
            <p class="text-warning">{{ translate('Shared options affect every food using them. Select them individually. Changing filters clears hidden selections.') }}</p>
            <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
                <label class="mb-0"><input type="checkbox" id="bulk-all" disabled> {{ translate('Select all matching options') }}</label>
                <span aria-live="polite">{{ translate('Selected') }}: <strong id="bulk-count">0</strong></span>
                <button type="submit" id="bulk-save" class="btn btn-primary" disabled>{{ translate('Assign add-on') }}</button>
            </div>
        </div>
        <div class="table-responsive" style="max-height: 55vh">
            <table class="table table-hover table-thead-bordered mb-0">
                <thead class="thead-light"><tr>
                    <th>{{ translate('Food option') }}</th>
                    <th>{{ translate('Categories') }}</th>
                    <th>{{ translate('Foods with Link Addons') }}</th>
                    <th>{{ translate('Status') }}</th>
                </tr></thead>
                <tbody>
                @foreach ($options as $option)
                    @php
                        $uses = $usage->get($option->id, collect());
                        $categoryIds = $uses->pluck('category_id')->map(fn ($id) => (int) $id)->unique()->values();
                        $enabled = $uses->where('link_addons', 1)->pluck('name')->unique();
                    @endphp
                    <tr data-option data-categories="{{ $categoryIds->implode(',') }}"
                        data-links="{{ $links->get($option->id, collect())->implode(',') }}">
                        <td>
                            <label class="mb-0"><input type="checkbox" value="{{ $option->id }}" disabled>
                                {{ $option->name }} #{{ $option->id }}
                            </label>
                            @if (!$option->status)
                                <span class="badge badge-soft-secondary">{{ translate('Inactive') }}</span>
                            @endif
                        </td>
                        <td>{{ $categoryIds->map(fn ($id) => optional($categories->get($id))->name ?? '#' . $id)->implode(', ') ?: '—' }}</td>
                        <td>
                            @if ($enabled->isNotEmpty())
                                <details><summary>{{ $enabled->count() }}</summary>{{ $enabled->implode(', ') }}</details>
                            @else
                                0
                            @endif
                        </td>
                        <td>
                            <span data-shared class="badge badge-soft-warning" hidden>{{ translate('Shared') }}</span>
                            <span data-linked class="badge badge-soft-success" hidden>{{ translate('Already linked') }}</span>
                        </td>
                    </tr>
                @endforeach
                <tr id="bulk-empty" hidden><td colspan="4" class="text-center">{{ translate('No matching options') }}</td></tr>
                </tbody>
            </table>
        </div>
    </form>
</div>
@endsection

@push('script_2')
<script>
(() => {
    const form = document.getElementById('bulk-assignment');
    const addon = form.querySelector('#bulk-addon');
    const category = form.querySelector('#bulk-category');
    const search = form.querySelector('#bulk-search');
    const all = form.querySelector('#bulk-all');
    const save = form.querySelector('#bulk-save');
    const parents = new Map(Array.from(category.options, opt => [opt.value, opt.dataset.parent]));
    const rows = Array.from(form.querySelectorAll('[data-option]'), row => ({
        row, box: row.querySelector('input'), name: row.querySelector('label').textContent.toLowerCase(),
        categories: row.dataset.categories.split(',').filter(Boolean),
        links: row.dataset.links.split(',').filter(Boolean),
        shared: row.querySelector('[data-shared]'), linked: row.querySelector('[data-linked]')
    }));
    let eligible = [];

    function update() {
        const ids = rows.filter(item => item.box.checked).map(item => item.box.value);
        const checked = eligible.filter(item => item.box.checked).length;
        all.disabled = !eligible.length;
        all.checked = !!eligible.length && checked === eligible.length;
        all.indeterminate = checked > 0 && !all.checked;
        form.querySelector('#bulk-count').textContent = ids.length;
        form.querySelector('#option-ids').value = JSON.stringify(ids);
        save.disabled = !ids.length;
    }

    function filter(reset) {
        const term = search.value.trim().toLowerCase();
        const matches = id => id === category.value || parents.get(id) === category.value;
        eligible = [];
        let visible = 0;
        for (const item of rows) {
            const {row, box, categories, links} = item;
            row.hidden = !item.name.includes(term) || (!!category.value && !categories.some(matches));
            if (!row.hidden) visible++;
            const shared = category.value ? !categories.every(matches) : categories.length > 1;
            const linked = links.includes(addon.value);
            item.shared.hidden = !shared;
            item.linked.hidden = !linked;
            box.disabled = !addon.value || row.hidden || linked;
            if (reset || box.disabled) box.checked = false;
            if (!box.disabled && !shared) eligible.push(item);
        }
        form.querySelector('#bulk-empty').hidden = visible > 0;
        update();
    }

    all.addEventListener('change', () => {
        eligible.forEach(item => item.box.checked = all.checked);
        update();
    });
    form.querySelector('tbody').addEventListener('change', update);
    search.addEventListener('input', () => filter(false));
    $(addon).on('change', () => filter(true));
    $(category).on('change', () => filter(true));
    if ($.fn.select2) $([addon, category]).select2({width: '100%'});
    form.addEventListener('submit', () => save.disabled = true);
    filter(true);
})();
</script>
@endpush
