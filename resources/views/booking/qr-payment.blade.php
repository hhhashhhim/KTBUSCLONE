<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="referrer" content="no-referrer"><title>Kainat Travels | QR payment</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#f0f7f6;color:#12392f;font:18px/1.5 system-ui,sans-serif;min-height:100vh;display:grid;place-items:center;padding:24px}
        main{width:min(680px,100%);background:white;border:1px solid #d7e6e0;border-radius:24px;padding:36px;text-align:center;box-shadow:0 16px 50px #153d2f12}
        .brand{font-weight:750;letter-spacing:.12em;font-size:14px;color:#008d68}h1{margin:14px 0 4px;font-size:32px}.amount{font-size:42px;font-weight:750;margin:16px 0}
        #qr{display:block;max-width:360px;width:100%;margin:20px auto;image-rendering:pixelated}#qr[hidden]{display:none}
        #status{background:#eef5f3;border-radius:12px;padding:18px}main.paid #status{background:#dcfce7;color:#14532d}main.paid_needs_review #status{background:#fff2cc;color:#713f12}
        .muted{color:#60756d;font-size:14px;overflow-wrap:anywhere}.test{background:#fff2cc;border-radius:8px;padding:8px;font-weight:bold}button{border:1px solid #008d68;background:white;color:#007254;border-radius:10px;padding:12px 22px;font:inherit;cursor:pointer}button:disabled{opacity:.6}
    </style>
</head>
<body><main id="card">
    <div class="brand">KAINAT TRAVELS</div>
    @if($payment['sandbox'])<p class="test">SANDBOX TEST — NOT A LIVE PAYMENT</p>@endif
    <h1 id="heading">Pay securely by QR</h1>
    <div class="amount">PKR {{ number_format($payment['amount'], 2) }}</div>
    <img id="qr" alt="Scan this QR with your banking app" hidden>
    <p id="status" role="status" aria-live="polite">{{ $payment['message'] }}</p>
    <p class="muted">Reference: {{ $payment['order_id'] }}</p>
    <p class="muted">Scanning is not confirmation. Please wait for “Payment confirmed” before leaving.</p>
    <button id="refresh" type="button">Check payment</button>
    <p id="connection" class="muted"></p>
</main>
<script>
    const initial = @json($payment);
    const endpoint = @json(url('api/qr/display/'.$token.'/status'));
    let busy = false, timer, state = initial;
    function draw(data) {
        state = data;
        document.getElementById('card').className = data.status;
        document.getElementById('status').textContent = data.message;
        document.getElementById('heading').textContent = data.status === 'paid' ? 'Payment confirmed' : data.status === 'paid_needs_review' ? 'Payment received — see staff' : 'Pay securely by QR';
        const img = document.getElementById('qr');
        img.hidden = !data.qr_image || Date.now() >= Date.parse(data.hold_until);
        if (!img.hidden) img.src = data.qr_image; else img.removeAttribute('src');
        if (['paid', 'paid_needs_review'].includes(data.status)) clearInterval(timer);
    }
    async function check() {
        if (busy) return; busy = true; document.getElementById('refresh').disabled = true;
        try {
            const response = await fetch(endpoint, {cache:'no-store', headers:{Accept:'application/json'}});
            if (!response.ok) throw new Error('Unavailable');
            draw(await response.json()); document.getElementById('connection').textContent = '';
        } catch (_) { document.getElementById('connection').textContent = 'Unable to check the bank right now. Do not pay again; ask staff to check this reference.'; }
        finally {busy = false; document.getElementById('refresh').disabled = false;}
    }
    draw(initial); timer = setInterval(check, 10000);
    // Hide a stale QR even while the status request is failing.
    setInterval(() => {if (Date.now() >= Date.parse(state.hold_until)) document.getElementById('qr').hidden = true;}, 1000);
    document.getElementById('refresh').addEventListener('click', check);
</script></body></html>
