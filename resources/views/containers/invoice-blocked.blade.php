@extends('layouts.app')

{{-- S7 2.12: the container is not invoiced before its costs are complete; what is missing, and where to put it right. --}}
@section('title', __('Invoice'))

@section('content')
<x-page-header :title="__('Invoice')" :back="route('containers.show', $container).'#invoice'" :back-label="__('Container')"
               :subtitle="$container->container_no ?: '#'.$container->id" />
<x-gate :result="$gate" />
@endsection
