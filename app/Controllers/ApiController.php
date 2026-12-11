<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\LeadService;

/**
 * Public, stateless website lead API (no cookies / sessions).
 * Auth: "Authorization: Bearer czx_live_<key>" — keys are stored as SHA-256 hashes only.
 * Must be called server-to-server (the key must never be placed in browser JavaScript).
 */
final class ApiController
{
    private float $t0;
    private ?array $key = null;

    public function __construct()
    {
        $this->t0 = microtime(true);
    }

    private function out(int $status, array $body, string $summary = ''): never
    {
        try {
            DB::insert('api_logs', ['api_key_id' => $this->key['id'] ?? null, 'endpoint' => mb_substr(Request::path(), 0, 120), 'method' => Request::method(), 'ip' => Request::ip(), 'status_code' => $status,
                'request_summary' => mb_substr($summary, 0, 1000), 'response_summary' => mb_substr(json_encode($body, JSON_UNESCAPED_UNICODE) ?: '', 0, 1000), 'duration_ms' => (int) ((microtime(true) - $this->t0) * 1000), 'created_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable) {
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function authenticate(string $scope): void
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''));
        $token = preg_replace('/^Bearer\s+/i', '', trim((string) $h));
        if (!RateLimiter::hit('api:ip:' . Request::ip(), 120, 60)) $this->out(429, ['ok' => false, 'error' => 'Too many requests.']);
        if (!preg_match('/^czx_live_[A-Za-z0-9]{40}$/', $token)) $this->out(401, ['ok' => false, 'error' => 'Missing or malformed API key.']);
        $key = DB::one('SELECT * FROM api_keys WHERE key_hash = ? AND is_active = 1 AND revoked_at IS NULL', [hash('sha256', $token)]);
        if (!$key) $this->out(401, ['ok' => false, 'error' => 'Invalid API key.']);
        $this->key = $key;
        if ($key['allowed_ips'] && !in_array(Request::ip(), array_map('trim', explode(',', $key['allowed_ips'])), true)) $this->out(403, ['ok' => false, 'error' => 'IP not allowed for this key.']);
        if (!in_array($scope, array_map('trim', explode(',', $key['scopes'])), true)) $this->out(403, ['ok' => false, 'error' => 'Key lacks scope ' . $scope . '.']);
        if (!RateLimiter::hit('api:key:' . $key['id'], (int) $key['rate_limit_per_minute'], 60)) $this->out(429, ['ok' => false, 'error' => 'Rate limit exceeded for this key.']);
        DB::query('UPDATE api_keys SET last_used_at = NOW() WHERE id = ?', [$key['id']]);
        Auth::actAs(null);
    }

    public function health(): void
    {
        $this->authenticate('leads:create');
        $this->out(200, ['ok' => true, 'service' => 'carzenx-business-suite', 'time' => date('c')]);
    }

    public function createLead(): void
    {
        $this->authenticate('leads:create');
        if (!str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) $this->out(415, ['ok' => false, 'error' => 'Send application/json.']);
        $b = Request::json();
        $summary = 'mobile=' . mask_mobile(preg_replace('/\D/', '', (string) ($b['mobile'] ?? $b['phone'] ?? ''))) . ' source=' . ($b['source'] ?? $b['form'] ?? '');
        $map = ['phone' => 'mobile', 'requirement' => 'product_code', 'amount' => 'loan_amount', 'employment' => 'employment_type', 'vehicle' => 'vehicle_model', 'vehicleYear' => 'vehicle_year', 'sourcePage' => 'source_page', 'ref' => 'external_ref', 'message' => 'notes'];
        foreach ($map as $from => $to) if (isset($b[$from]) && !isset($b[$to])) $b[$to] = $b[$from];
        $prodAlias = ['new-car-loan' => 'new_car_loan', 'used-car-loan' => 'used_car_loan', 'car-refinance' => 'car_refinance', 'bt-top-up' => 'car_loan_bt'];
        if (isset($b['product_code'])) $b['product_code'] = $prodAlias[$b['product_code']] ?? $b['product_code'];
        $empAlias = ['salaried' => 'salaried', 'self-employed' => 'self_employed_business', 'business' => 'self_employed_business', 'professional' => 'self_employed_professional'];
        if (isset($b['employment_type']) && is_string($b['employment_type'])) $b['employment_type'] = $empAlias[strtolower($b['employment_type'])] ?? (in_array($b['employment_type'], ['salaried', 'self_employed_business', 'self_employed_professional', 'retired', 'other'], true) ? $b['employment_type'] : 'other');
        if (isset($b['loan_amount']) && is_string($b['loan_amount'])) $b['loan_amount'] = preg_replace('/[^\d.]/', '', $b['loan_amount']);
        try {
            $d = Validator::validate($b, [
                'name' => 'required|len:150', 'mobile' => 'required|mobile', 'email' => 'nullable|email|len:190', 'city' => 'nullable|len:80', 'state' => 'nullable|len:80', 'pincode' => 'nullable|pincode',
                'employment_type' => 'nullable|in:salaried,self_employed_business,self_employed_professional,retired,other', 'monthly_income' => 'nullable|money', 'loan_amount' => 'nullable|money', 'product_code' => 'nullable|len:40',
                'vehicle_make' => 'nullable|len:60', 'vehicle_model' => 'nullable|len:80', 'vehicle_year' => 'nullable|year', 'notes' => 'nullable|len:2000', 'source' => 'nullable|len:40', 'source_page' => 'nullable|len:255', 'external_ref' => 'nullable|len:60',
                'utm_source' => 'nullable|len:100', 'utm_medium' => 'nullable|len:100', 'utm_campaign' => 'nullable|len:150', 'utm_term' => 'nullable|len:150', 'utm_content' => 'nullable|len:150', 'branch_code' => 'nullable|len:20',
            ]);
        } catch (ValidationException $e) {
            $this->out(422, ['ok' => false, 'error' => 'Validation failed.', 'errors' => $e->errors], $summary);
        }
        if (($b['consent'] ?? false) !== true) $this->out(422, ['ok' => false, 'error' => 'Explicit customer consent (consent: true) is required.', 'errors' => ['consent' => 'Required']], $summary);
        if ($d['external_ref'] && ($ex = DB::one('SELECT lead_code FROM leads WHERE external_ref = ? AND deleted_at IS NULL', [$d['external_ref']]))) {
            $this->out(200, ['ok' => true, 'duplicate' => true, 'lead_id' => $ex['lead_code'], 'message' => 'Already received.'], $summary);
        }
        $branch = $d['branch_code'] ? DB::value('SELECT id FROM branches WHERE code = ? AND is_active = 1', [$d['branch_code']]) : null;
        $branch = $branch ?: $this->key['default_branch_id'];
        $source = $d['source'] ? DB::value('SELECT id FROM lead_sources WHERE code = ? AND is_active = 1', [$d['source']]) : null;
        $source = $source ?: ($this->key['default_source_id'] ?: DB::value("SELECT id FROM lead_sources WHERE code = 'website'"));
        $dups = LeadService::duplicates($d['mobile']);
        $lead = [
            'name' => $d['name'], 'mobile' => $d['mobile'], 'email' => $d['email'], 'city' => $d['city'], 'state' => $d['state'], 'pincode' => $d['pincode'], 'employment_type' => $d['employment_type'],
            'monthly_income' => $d['monthly_income'], 'loan_amount' => $d['loan_amount'], 'loan_product_id' => $d['product_code'] ? DB::value('SELECT id FROM loan_products WHERE code = ? AND deleted_at IS NULL', [$d['product_code']]) : null,
            'vehicle_make' => $d['vehicle_make'], 'vehicle_model' => $d['vehicle_model'], 'vehicle_year' => $d['vehicle_year'], 'notes' => $d['notes'], 'lead_source_id' => $source ?: null, 'branch_id' => $branch ?: null,
            'priority' => 'medium', 'utm_source' => $d['utm_source'], 'utm_medium' => $d['utm_medium'], 'utm_campaign' => $d['utm_campaign'], 'utm_term' => $d['utm_term'], 'utm_content' => $d['utm_content'], 'source_page' => $d['source_page'], 'external_ref' => $d['external_ref'],
        ];
        try {
            $id = LeadService::create($lead, 'api', ['purpose' => 'Contact and loan assistance', 'consent_text' => mb_substr((string) ($b['consent_text'] ?? 'Website form consent checkbox'), 0, 1000), 'granted' => 1, 'channel' => 'website',
                'ip' => mb_substr((string) ($b['customer_ip'] ?? ''), 0, 45) ?: null, 'user_agent' => mb_substr((string) ($b['customer_user_agent'] ?? ''), 0, 255) ?: null]);
        } catch (\Throwable $e) {
            \App\Core\ErrorHandler::log($e);
            $this->out(500, ['ok' => false, 'error' => 'Could not save the lead. Please retry.'], $summary);
        }
        if ($dups) LeadService::activity($id, 'system', 'Website submission matches existing lead(s): ' . implode(', ', array_column($dups, 'lead_code')));
        $code = DB::value('SELECT lead_code FROM leads WHERE id = ?', [$id]);
        $this->out(201, ['ok' => true, 'lead_id' => $code, 'possible_duplicate' => (bool) $dups], $summary);
    }
}
