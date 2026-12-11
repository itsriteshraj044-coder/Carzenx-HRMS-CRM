# Website Lead API

Full interactive reference (with your live base URL, lead-source and product codes): **API keys → Documentation** inside the app.

## Authentication
- Create a key in **Website Lead API**. The plaintext key (`czx_live_` + 40 chars) is shown **once**; only a SHA-256 hash is stored.
- Send `Authorization: Bearer czx_live_…` from your **server**. Never expose the key in browser JavaScript.
- Optional per-key IP allow-list and per-key rate limit (default 30/min). Global limit: 120 requests/min per IP.

## Endpoints
| Method | Path | Description |
|---|---|---|
| POST | `/api/v1/leads` | Create a lead (JSON) |
| GET | `/api/v1/health` | Verify key / connectivity |

## POST /api/v1/leads
Required: `name`, `mobile` (Indian 10-digit; +91/0 prefixes accepted), `consent: true`.
Optional: `email, city, state, pincode, employment_type, monthly_income, product_code, loan_amount, vehicle_make, vehicle_model, vehicle_year, notes, source, branch_code, external_ref, utm_source, utm_medium, utm_campaign, utm_term, utm_content, consent_text, customer_ip, customer_user_agent`.
Aliases accepted from the current carzenx.in form: `phone, requirement, amount, employment, vehicle, vehicleYear, sourcePage, ref, message`.

Behaviour: validation → idempotency on `external_ref` → branch (`branch_code` or key default) → source (`source` or key default) → duplicate check by mobile (flagged, not rejected) → automatic round-robin assignment → consent record → audit + API log.

| Status | Body |
|---|---|
| 201 | `{"ok":true,"lead_id":"LD-2512-00042","possible_duplicate":false}` |
| 200 | `{"ok":true,"duplicate":true,"lead_id":"…"}` (same `external_ref`) |
| 401 / 403 | invalid key / IP / scope |
| 415 | body is not JSON |
| 422 | `{"ok":false,"errors":{"mobile":"…"}}` |
| 429 | rate limited |
| 500 | server error — retry with the same `external_ref` |

## Example (cURL)
```bash
curl -X POST https://app.carzenx.in/api/v1/leads \
  -H "Authorization: Bearer $CRM_API_KEY" -H "Content-Type: application/json" \
  -d '{"name":"Ravi Kumar","mobile":"9876543210","city":"Mumbai","product_code":"new_car_loan","loan_amount":"800000","consent":true,"external_ref":"CZX-251209-ABC12","utm_source":"google"}'
```

## Integrating the existing carzenx.in site
The site already stores enquiries in `public/api/enquiries.php`. Add the server-side forwarding snippet shown on the in-app documentation page after the enquiry is stored, with the key in the site's private `.env` (`CRM_API_KEY`). **Do not deploy changes to the live website without authorisation from Carzenx.**

## Logs
Every call is logged (masked mobile, status, duration) under **Website Lead API → Request logs**; retention is configurable (Settings → Data retention).
