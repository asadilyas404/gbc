@extends('layouts.vendor.app')

@section('title', translate('Call requests'))

@section('content')
    <div class="content container-fluid">
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-sm mb-2 mb-sm-0">
                    <h1 class="page-header-title">{{ translate('Call requests') }}</h1>
                </div>
            </div>
        </div>

        @include('vendor-views.call-requests._inbox')
    </div>
@endsection
