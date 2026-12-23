@extends('store.checkout')

@push('head')
    @vite('resources/js/market-delivery.js')
    <style>
        .storefront .market-prefix{position:relative}
        .market-prefix [data-prefix]:not([hidden]){display:flex;gap:9px;align-items:center}
        .storefront .market-prefix select{cursor:pointer;position:absolute;inset:0;height:100%;opacity:0;padding:0}
        .market-prefix:focus-within{outline:2px solid var(--primary);outline-offset:-2px}
    </style>
@endpush

@php
    $deliveryCheckout = true;
    $items = $marketCartQuote['items'];
    $subtotal = $marketCartQuote['subtotal'];
    $shipping = $marketCartQuote['shipping'];
    $country = $deliveryMarkets[$marketCode] ?? null;
    $contact = isset($contactMarkets[$delivery['contact_country']]) ? $delivery['contact_country'] : $marketCode;
    $paymentFees = ['tabby' => 0, 'tamara' => 0];
    $selectedPaymentMethod = null;
@endphp
