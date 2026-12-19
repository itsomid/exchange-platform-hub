@extends('mail.layout.master-mail-layout')
@section('title', $title)
@section('header')
    {{ $title }}
@endsection
@section('content')
    <div style="text-align: right"> سلام مدیر عزیز،</div>
    <br>

    <div style="text-align: right">
        برداشت زیر انجام نشد. مبلغ مسدودشده آزاد شد و به موجودی قابل استفاده کاربر برگشت.
    </div>
    <br>

    <div style="text-align: right">
        <strong>جزئیات برداشت:</strong>
        <ul style="text-align: right; direction: rtl;">
            @foreach ($details as $label => $value)
                <li>{{ $label }}: <bdi>{{ $value }}</bdi></li>
            @endforeach
        </ul>
    </div>

    <div style="text-align: right">
        <strong>علت خطا:</strong>
        <div dir="ltr" style="text-align: left; background-color: #f1f1f1; border-radius: 4px; padding: 10px; margin-top: 8px;">{{ $reason }}</div>
    </div>

@endsection
