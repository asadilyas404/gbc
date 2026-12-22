@extends('layouts.vendor.app')

@section('title', translate('messages.add_new_option'))

@push('css_or_js')
@endpush

@section('content')
    <div class="content container-fluid">
        <!-- Page Header -->
        <div class="page-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <h1 class="page-header-title"><i class="tio-add-circle-outlined"></i> {{ translate('messages.add_new_option') }}
            </h1>
            <a href="{{ route('vendor.options-list.bulk-addon') }}" class="btn btn-primary btn-sm">
                {{ translate('Assign add-on to options') }}
            </a>
        </div>
        <!-- End Page Header -->
        <div class="card">
            <div class="card-body">
                <form action="{{ route('vendor.options-list.store') }}" method="post" class="row">
                    @csrf
                    @php($language = \App\Models\BusinessSetting::where('key', 'language')->first())
                    @php($language = $language->value ?? null)
                    @php($default_lang = str_replace('_', '-', app()->getLocale()))
                    @if ($language)
                        <div class="col-12">
                            <div class="js-nav-scroller hs-nav-scroller-horizontal">
                                <ul class="nav nav-tabs mb-4">
                                    <li class="nav-item">
                                        <a class="nav-link lang_link active" href="#"
                                            id="default-link">{{ translate('Default') }}</a>
                                    </li>
                                    @foreach (json_decode($language) as $lang)
                                        <li class="nav-item">
                                            <a class="nav-link lang_link" href="#"
                                                id="{{ $lang }}-link">{{ \App\CentralLogics\Helpers::get_language_name($lang) . '(' . strtoupper($lang) . ')' }}</a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                        <div class="form-group col-md-6 lang_form" id="default-form">
                            <label class="input-label"
                                for="exampleFormControlInput1">{{ translate('messages.name') }}</label>
                            <input type="text" name="name[]" class="form-control"
                                placeholder="{{ translate('messages.Ex :') }} {{ translate('Option Name') }}" required
                                maxlength="191">
                        </div>
                        <input type="hidden" name="lang[]" value="default">
                        @foreach (json_decode($language) as $lang)
                            <div class="form-group col-md-6 d-none lang_form" id="{{ $lang }}-form">
                                <label class="form-label" for="exampleFormControlInput1">{{ translate('messages.name') }}
                                    ({{ strtoupper($lang) }})</label>
                                <input type="text" name="name[]" class="form-control h--45px"
                                    placeholder="{{ translate('Ex : Option Name ') }}" maxlength="191">
                            </div>
                            <input type="hidden" name="lang[]" value="{{ $lang }}">
                        @endforeach
                    @else
                        <div class="form-group col-md-6 lang_form" id="default-form">
                            <label class="input-label"
                                for="exampleFormControlInput1">{{ translate('messages.name') }}</label>
                            <input type="text" name="name[]" class="form-control"
                                placeholder="{{ translate('messages.Ex :') }} {{ translate('Option Name') }}" required
                                maxlength="191">
                        </div>
                        <input type="hidden" name="lang[]" value="default">
                    @endif

                    <div class="form-group col-md-6">
                        <label class="form-label" for="exampleFormControlInput1">{{ translate('messages.price') }}</label>
                        <input type="number" min="0" max="999999999999.99" name="price" step="0.01"
                            class="form-control h--45px" placeholder="{{ translate('Ex : 100.00') }}"
                            value="{{ old('price') }}">
                    </div>

                    <div class="form-group col-md-12">
                        <label class="form-label">Option Add-ons</label>
                        <select name="addon_ids[]" class="form-control js-select2-custom" multiple>
                            @foreach ($addons as $addon)
                                <option value="{{ $addon->id }}" {{ in_array((string) $addon->id, array_map('strval', (array) old('addon_ids', [])), true) ? 'selected' : '' }}>
                                    {{ $addon->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-12">
                        <div class="btn--container justify-content-end">
                            <button type="reset" id="reset_btn"
                                class="btn btn--reset">{{ translate('messages.reset') }}</button>
                            <button type="submit" class="btn btn--primary">{{ translate('messages.submit') }}</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card mt-4">
            <div class="card-header py-2 border-0">
                <div class="search--button-wrapper">
                    <h5 class="card-title">
                        {{ translate('messages.options_list') }}<span class="badge badge-soft-dark ml-2"
                            id="itemCount">{{ $options->total() }}</span>
                    </h5>
                    <div id="search-form">
                        <form>
                            <div class="input-group input--group">
                                <input autocomplete="false" type="text" class="d-none">
                                <input type="text" name="search" value="{{ request()->search ?? null }}"
                                    class="form-control" placeholder="{{ translate('Ex : Search by Option Name') }}">
                                <button type="submit" class="btn btn--secondary">
                                    <i class="tio-search"></i>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <!-- Table -->
            <div class="table-responsive datatable-custom">
                <table id="columnSearchDatatable"
                    class="table table-borderless table-thead-bordered table-nowrap table-align-middle card-table"
                    data-hs-datatables-options='{
                         "order": [],
                         "orderCellsTop": true,
                         "paging":false
                       }'>
                    <thead class="thead-light">
                        <tr>
                            <th class="w-100px">{{ translate('messages.sl') }}</th>
                            <th class="w-70p">{{ translate('messages.name') }}</th>
                            <th class="text-center w-100px">{{ translate('messages.price') }}</th>
                            <th class="text-center w-100px">{{ translate('messages.status') }}</th>
                            @if (!app()->environment('local'))
                                <th class="text-center w-100px">{{ translate('messages.action') }}</th>
                            @endif
                        </tr>
                    </thead>

                    <tbody>
                        @foreach ($options as $key => $option)
                            <tr>
                                <td>{{ $key + 1 }}</td>
                                <td>
                                    <span class="d-block font-size-sm text-body">
                                        {{ Str::limit($option['name'], 50, '...') }}
                                    </span>
                                </td>
                                <td class="text-center">
                                    <span class="d-block font-size-sm text-body">
                                        {{ \App\CentralLogics\Helpers::format_currency($option['price'] ?? 0) }}
                                    </span>
                                </td>
                                <td>
                                    @if (isset($option['id']) && !empty($option['id']))
                                        <div class="d-flex">
                                            <div class="mx-auto">
                                                <label class="toggle-switch toggle-switch-sm mr-2" data-toggle="tooltip"
                                                    data-placement="top"
                                                    title="{{ translate('messages.Change_option_status') }}"
                                                    for="statusCheckbox{{ $option->id }}">
                                                    <input type="checkbox"
                                                        data-url="{{ route('vendor.options-list.status', [$option['id'], $option->status ? 0 : 1]) }}"
                                                        class="toggle-switch-input redirect-url"
                                                        id="statusCheckbox{{ $option->id }}"
                                                        {{ $option->status ? 'checked' : '' }}>
                                                    <span class="toggle-switch-label">
                                                        <span class="toggle-switch-indicator"></span>
                                                    </span>
                                                </label>
                                            </div>
                                        </div>
                                    @endif
                                </td>
                                @if (!app()->environment('local'))
                                    <td>
                                        @if (isset($option['id']) && !empty($option['id']))
                                            <div class="btn--container justify-content-center">
                                                <a class="btn action-btn btn--primary btn-outline-primary"
                                                    href="{{ route('vendor.options-list.edit', ['id' => $option['id']]) }}"
                                                    title="{{ translate('messages.edit_option') }}"><i
                                                        class="tio-edit"></i></a>
                                                <a class="btn action-btn btn--danger btn-outline-danger form-alert"
                                                    href="javascript:" data-id="option-{{ $option['id'] }}"
                                                    data-message="{{ translate('Want to delete this option ?') }}"
                                                    title="{{ translate('messages.delete_option') }}"><i
                                                        class="tio-delete-outlined"></i></a>
                                                <form
                                                    action="{{ route('vendor.options-list.delete', ['id' => $option['id']]) }}"
                                                    method="post" id="option-{{ $option['id'] }}">
                                                    @csrf @method('delete')
                                                </form>
                                            </div>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if (count($options) === 0)
                    <div class="empty--data">
                        <img src="{{ dynamicAsset('/public/assets/admin/img/empty.png') }}" alt="public">
                        <h5>
                            {{ translate('no_data_found') }}
                        </h5>
                    </div>
                @endif
                <table>
                    <tfoot>
                        {!! $options->links() !!}
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

@endsection

@push('script_2')
    <script>
        "use strict";
        $(document).on('ready', function() {
            // Language switching functionality
            $(".lang_link").click(function(e) {
                e.preventDefault();
                $(".lang_link").removeClass('active');
                $(".lang_form").addClass('d-none');
                $(this).addClass('active');
                let form_id = this.id;
                let lang = form_id.substring(0, form_id.length - 5);
                $("#" + lang + "-form").removeClass('d-none');
                if (lang === "default") {
                    $(".default-form").removeClass("d-none");
                }
            });

            // INITIALIZATION OF DATATABLES
            // =======================================================
            let datatable = $.HSCore.components.HSDatatables.init($('#columnSearchDatatable'));

            $('#column1_search').on('keyup', function() {
                datatable
                    .columns(1)
                    .search(this.value)
                    .draw();
            });

            // INITIALIZATION OF SELECT2
            // =======================================================
            $('.js-select2-custom').each(function() {
                let select2 = $.HSCore.components.HSSelect2.init($(this));
            });
        });
    </script>
@endpush
