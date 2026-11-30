@extends('layouts.app')
@section('title','Ubah promo')
@section('crumb','Promo & harga')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PROMO</div><h1>{{ $promo->name }}</h1></div><a class="btn btn-secondary" href="{{ route('promos.index') }}">Kembali</a></div>
<div class="card form-card">@include('promos._form')</div>
@endsection
