{!! $settings['tradingName'] !!}: order {!! $order->reference !!}

Your payment of {!! $amount !!} has been refunded.

{!! $explanation !!}

{!! $timescale !!}

No tickets were issued for this order.

@include('mail.partials.footer-text')
