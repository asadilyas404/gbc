@extends('layouts.vendor.app')
@section('title', translate('Assign or remove add-ons'))

@section('content')
<div class="content container-fluid">
    <div class="page-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <h1 class="page-header-title">{{ translate('Assign or remove add-ons') }}</h1>
        <a href="{{ route('vendor.options-list.add-new') }}">{{ translate('Food options') }}</a>
    </div>
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif
    <form id="bulk-assignment" method="post" action="{{ route('vendor.options-list.assign-addon') }}" class="card">
        @csrf
        <input type="hidden" name="changes" id="bulk-changes">
        <input type="hidden" name="confirm_remove" value="1" disabled>
        <div class="card-body">
            <div class="row">
                <div class="form-group col-md-6 col-lg-3">
                    <label for="bulk-addon">{{ translate('Add-on') }}</label>
                    <select id="bulk-addon" name="addon_id" class="form-control" required>
                        <option value="">{{ translate('Choose an add-on') }}</option>
                        @foreach ($addons as $addon)
                            <option value="{{ $addon->id }}" data-active="{{ (int) $addon->status }}" {{ old('addon_id', request('addon_id')) == $addon->id ? 'selected' : '' }}>
                                {{ $addon->name }} (#{{ $addon->id }})
                                @if (!$addon->status)
                                    ({{ translate('Inactive') }})
                                @endif
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-6 col-lg-3">
                    <label for="bulk-category">{{ translate('Category') }}</label>
                    <select id="bulk-category" class="form-control">
                        <option value="">{{ translate('All categories') }}</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" data-parent="{{ $category->parent_id }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-6 col-lg-3">
                    <label for="bulk-search">{{ translate('Search options') }}</label>
                    <input type="search" class="form-control" id="bulk-search" placeholder="{{ translate('Option name or ID') }}">
                </div>
                <div class="form-group col-md-6 col-lg-3">
                    <label for="bulk-view">{{ translate('Show') }}</label>
                    <select id="bulk-view" class="form-control">
                        <option value="all">{{ translate('All options (linked first)') }}</option>
                        <option value="linked">{{ translate('Saved links') }}</option>
                        <option value="changed">{{ translate('Unsaved changes') }}</option>
                    </select>
                </div>
            </div>
            <p class="text-muted mb-2">{{ translate('Switch each option on or off, then save. Changing filters keeps your edits.') }}</p>
            <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
                <span aria-live="polite">
                    {{ translate('Linked') }}: <strong id="bulk-count">0</strong> &middot;
                    {{ translate('To add') }}: <strong id="bulk-add">0</strong> &middot;
                    {{ translate('To remove') }}: <strong id="bulk-remove">0</strong>
                </span>
                <button type="submit" id="bulk-save" class="btn btn-primary" disabled
                    data-discard="{{ translate('Discard unsaved changes and switch add-ons?') }}"
                    data-confirm="{{ translate('Number of links to remove') }}">
                    {{ translate('Save') }}
                </button>
            </div>
        </div>
        <p id="bulk-prompt" class="text-center text-muted py-3">{{ translate('Choose an add-on to see food options') }}</p>
        <div id="bulk-results" hidden class="table-responsive" style="max-height: 55vh">
            <table class="table table-hover table-thead-bordered mb-0">
                <thead class="thead-light"><tr>
                    <th>{{ translate('Food option') }}</th>
                    <th>{{ translate('Categories') }}</th>
                    <th>{{ translate('Foods with Link Addons') }}</th>
                    <th>{{ translate('Linked') }}</th>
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
                            <label class="mb-0" for="option-{{ $option->id }}">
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
                            <label class="toggle-switch toggle-switch-sm mb-0">
                                <input type="checkbox" role="switch" class="toggle-switch-input"
                                    id="option-{{ $option->id }}" value="{{ $option->id }}" disabled>
                                <span class="toggle-switch-label"><span class="toggle-switch-indicator"></span></span>
                            </label>
                            <span data-dirty class="badge badge-soft-info" hidden>{{ translate('Changed') }}</span>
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
    const save = form.querySelector('#bulk-save');
    const view = form.querySelector('#bulk-view');
    const body = form.querySelector('tbody');
    const empty = form.querySelector('#bulk-empty');
    const parents = new Map(Array.from(category.options, opt => [opt.value, opt.dataset.parent]));
    const rows = Array.from(body.querySelectorAll('[data-option]'), row => ({
        row, box: row.querySelector('input'), name: row.querySelector('label').textContent.toLowerCase(),
        categories: row.dataset.categories.split(',').filter(Boolean),
        links: row.dataset.links.split(',').filter(Boolean),
        dirty: row.querySelector('[data-dirty]')
    }));
    let current = '';
    const changed = item => item.box.checked !== item.original;

    function refresh() {
        const term = search.value.trim().toLowerCase();
        const matches = id => id === category.value || parents.get(id) === category.value;
        const changes = {add: [], remove: []};
        let linked = 0;
        let visible = 0;
        for (const item of rows) {
            const {row, box, categories} = item;
            // Compute the complete draft before applying visibility filters.
            if (box.checked) linked++;
            if (changed(item)) changes[box.checked ? 'add' : 'remove'].push(box.value);
            item.dirty.hidden = !changed(item);
            row.hidden = !item.name.includes(term) || (category.value && !categories.some(matches))
                || (view.value === 'linked' && !item.original)
                || (view.value === 'changed' && !changed(item));
            if (!row.hidden) visible++;
        }
        empty.hidden = visible > 0;
        form.querySelector('#bulk-count').textContent = linked;
        form.querySelector('#bulk-add').textContent = changes.add.length;
        form.querySelector('#bulk-remove').textContent = changes.remove.length;
        form.querySelector('#bulk-changes').value = JSON.stringify(changes);
        save.disabled = !changes.add.length && !changes.remove.length;
    }

    function loadAddon() {
        if (current && addon.value !== current && rows.some(changed) && !window.confirm(save.dataset.discard)) {
            $(addon).val(current).trigger('change.select2');
            return;
        }
        current = addon.value;
        const active = addon.selectedOptions[0]?.dataset.active === '1';
        form.querySelector('#bulk-prompt').hidden = !!current;
        form.querySelector('#bulk-results').hidden = !current;
        view.value = 'all';
        for (const item of rows) {
            item.original = item.links.includes(current);
            item.box.checked = item.original;
            item.box.disabled = !current || (!active && !item.original);
        }
        // Keep rows stable while editing, including when a link is switched off.
        const ordered = rows.filter(item => item.original).concat(rows.filter(item => !item.original));
        body.replaceChildren(...ordered.map(item => item.row), empty);
        refresh();
    }

    body.addEventListener('change', refresh);
    search.addEventListener('input', refresh);
    view.addEventListener('change', refresh);
    $(category).on('change', refresh);
    $(addon).on('change', () => { if (addon.value !== current) loadAddon(); });
    if ($.fn.select2) $([addon, category]).select2({width: '100%'});
    loadAddon();
    form.addEventListener('submit', event => {
        const edits = rows.filter(changed);
        if (!edits.length || addon.value !== current) return event.preventDefault();
        const removed = edits.filter(item => !item.box.checked);
        if (removed.length && !window.confirm(addon.selectedOptions[0].text.trim() + '\n' +
            save.dataset.confirm + ': ' + removed.length)) return event.preventDefault();
        form.elements.confirm_remove.disabled = !removed.length;
        save.disabled = true;
    });
})();
</script>
@endpush
