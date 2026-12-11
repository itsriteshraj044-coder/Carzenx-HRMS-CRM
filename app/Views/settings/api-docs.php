<?php echo page_header('Website lead API', 'Server-to-server integration for carzenx.in enquiry forms'); ?>
<div class="grid gap-5 xl:grid-cols-3">
<div class="card xl:col-span-2"><div class="card-body space-y-5 text-sm leading-relaxed">
  <section><h2 class="mb-2 text-base font-semibold">Endpoint</h2>
    <pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 text-xs text-ink-100">POST <?= e($base) ?>/api/v1/leads
Authorization: Bearer czx_live_&lt;40 characters&gt;
Content-Type: application/json</pre>
    <p class="mt-2 text-ink-600 dark:text-ink-300">Health check: <code>GET <?= e($base) ?>/api/v1/health</code> with the same header.</p></section>
  <section><h2 class="mb-2 text-base font-semibold">Request body</h2>
    <pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 text-xs text-ink-100">{
  "name": "Ravi Kumar",              // required
  "mobile": "9876543210",            // required, Indian mobile (+91/0 prefixes accepted)
  "email": "ravi@example.com",
  "city": "Mumbai", "state": "Maharashtra", "pincode": "400001",
  "employment_type": "salaried",     // salaried | self_employed_business | self_employed_professional | retired | other
  "monthly_income": "60000",
  "product_code": "new_car_loan",    // see product codes
  "loan_amount": "800000",
  "vehicle_make": "Maruti", "vehicle_model": "Brezza", "vehicle_year": 2025,
  "notes": "Customer message",
  "source": "website",               // optional lead source code
  "branch_code": "BR001",            // optional; else the key's default branch
  "external_ref": "CZX-251209-ABC12",// your enquiry reference (idempotency)
  "utm_source": "google", "utm_medium": "cpc", "utm_campaign": "diwali",
  "consent": true,                   // required: explicit customer consent
  "consent_text": "I agree to be contacted…",
  "customer_ip": "203.0.113.5", "customer_user_agent": "Mozilla/5.0 …"
}</pre>
    <p class="mt-2 text-ink-600 dark:text-ink-300">The existing carzenx.in field names (<code>phone</code>, <code>requirement</code>, <code>amount</code>, <code>employment</code>, <code>vehicleYear</code>, <code>sourcePage</code>, <code>ref</code>, <code>message</code>) are also accepted.</p></section>
  <section><h2 class="mb-2 text-base font-semibold">Responses</h2>
    <ul class="list-disc space-y-1 pl-5"><li><code>201</code> <code>{"ok":true,"lead_id":"LD-2512-00042","possible_duplicate":false}</code></li><li><code>200</code> duplicate <code>external_ref</code> — returns the existing lead ID (safe to retry)</li>
      <li><code>401/403</code> invalid key, IP or scope · <code>415</code> not JSON · <code>422</code> validation errors (<code>errors</code> object) · <code>429</code> rate limited · <code>500</code> retry later</li></ul></section>
  <section><h2 class="mb-2 text-base font-semibold">PHP integration for carzenx.in (server-side)</h2>
    <p class="mb-2 text-ink-600 dark:text-ink-300">Add after the enquiry is stored in <code>public/api/enquiries.php</code>. Keep the key in the website's private <code>.env</code> as <code>CRM_API_KEY</code>. This does not change the live site until you deploy it.</p>
    <pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 text-xs text-ink-100">$key = getenv('CRM_API_KEY');
if ($key) {
    $payload = $d + ['consent' =&gt; (bool) $d['consent'], 'external_ref' =&gt; $ref,
        'customer_ip' =&gt; $ip, 'customer_user_agent' =&gt; $d['userAgent'] ?? '', 'source' =&gt; 'website'];
    $ch = curl_init('<?= e($base) ?>/api/v1/leads');
    curl_setopt_array($ch, [
        CURLOPT_POST =&gt; true,
        CURLOPT_HTTPHEADER =&gt; ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
        CURLOPT_POSTFIELDS =&gt; json_encode($payload),
        CURLOPT_RETURNTRANSFER =&gt; true, CURLOPT_TIMEOUT =&gt; 8,
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code &gt;= 500 || $res === false) { /* queue locally and retry; external_ref keeps it idempotent */ }
}</pre></section>
  <section><h2 class="mb-2 text-base font-semibold">Security</h2>
    <ul class="list-disc space-y-1 pl-5"><li>Never expose the key in browser JavaScript or HTML — call the API from your server only.</li><li>Restrict the key to your web server's outbound IP when known.</li><li>Keys are stored as SHA-256 hashes; revoke and re-issue if leaked.</li><li>Every request is logged (masked mobile) under API request logs.</li></ul></section>
</div></div>
<div class="space-y-5">
  <div class="card"><div class="card-header"><h2 class="card-title">Source codes</h2></div><div class="card-body space-y-1 text-xs"><?php foreach ($sources as $c => $n) echo '<div class="flex justify-between"><code>' . e($c) . '</code><span>' . e($n) . '</span></div>'; ?></div></div>
  <div class="card"><div class="card-header"><h2 class="card-title">Product codes</h2></div><div class="card-body space-y-1 text-xs"><?php foreach ($products as $c => $n) echo '<div class="flex justify-between"><code>' . e($c) . '</code><span>' . e($n) . '</span></div>'; ?></div></div>
</div>
</div>
