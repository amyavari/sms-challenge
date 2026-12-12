# HTTP API

Base path: `/api/v1`

The API accepts and returns JSON. Request bodies must be sent as `application/json`.
Batch and message reports are [JSON:API](https://jsonapi.org/) documents and are served as
`application/vnd.api+json`; every other endpoint returns plain JSON.

## Authentication

There is no token or password in this demo. Identify the caller with the user UUID returned by
`POST /v1/users`:

```http
X-User-Id: 0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b
```

`POST /v1/users` and `GET /v1/ping` are the only endpoints that do not require this header.
A missing or unknown user id is rejected with `401`.

## Headers

### Request

| Header | Required | Value |
|---|---|---|
| `X-User-Id` | All endpoints except `POST /v1/users` and `GET /v1/ping` | Existing user UUID |
| `Content-Type` | Requests with a body | `application/json` |
| `Accept` | Optional | `application/json` (or `application/vnd.api+json` for report endpoints) |

### Response

| Header | Value |
|---|---|
| `Content-Type` | `application/json` for plain JSON endpoints, `application/vnd.api+json` for batch/message reports |

## Error shape

Failed requests use Laravel's standard JSON error envelope.

Non-validation errors:

```json
{
  "message": "Insufficient balance."
}
```

Validation errors (`422`) add an `errors` object keyed by field:

```json
{
  "message": "The amount field must be greater than 0.",
  "errors": {
    "amount": [
      "The amount field must be greater than 0."
    ]
  }
}
```

The first validation message is repeated in `message`, with ` (and N more errors)` appended when
there are several.

A few paths currently return an empty message, e.g. missing user (`401`) and a batch
owned by another user (`404`):

```json
{
  "message": ""
}
```

## Status codes

| Code | Meaning |
|---|---|
| `200 OK` | Read succeeded |
| `201 Created` | Resource created (user, credit charge) |
| `202 Accepted` | Message batch accepted and queued for asynchronous sending |
| `401 Unauthorized` | `X-User-Id` is missing or does not match a user |
| `402 Payment Required` | Account balance is lower than the batch cost; nothing is stored or charged |
| `404 Not Found` | Batch does not exist, belongs to another user, or the batch id is not a UUID |
| `422 Unprocessable Entity` | Request validation failed |
| `429 Too Many Requests` | Endpoint rate limit exceeded; retry after the `Retry-After` header |
| `500 Internal Server Error` | Unexpected server failure |

Per endpoint:

| Endpoint | Success | Failures |
|---|---|---|
| `GET /v1/ping` | `200` | `429` |
| `POST /v1/users` | `201` | - |
| `GET /v1/credit` | `200` | `401`, `429` |
| `POST /v1/credit/charges` | `201` | `401`, `422` |
| `POST /v1/normal` | `202` | `401`, `402`, `422`, `429` |
| `POST /v1/express` | `202` | `401`, `402`, `422`, `429` |
| `GET /v1/batches` | `200` | `401`, `429` |
| `GET /v1/batches/{batch}` | `200` | `401`, `404`, `429` |
| `GET /v1/batches/{batch}/messages` | `200` | `401`, `404`, `429` |

---

## `GET /v1/ping`

Health probe. No authentication.

**Response `200`**

```json
{
  "message": "pong"
}
```

---

## `POST /v1/users`

Creates a new user and an account with balance `0`. No authentication and no request body.

**Response `201`**

```json
{
  "user_id": "0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b"
}
```

Use this id as `X-User-Id` on every other endpoint. A new user has no credit; fund it with
`POST /v1/credit/charges` before sending messages.

---

## `GET /v1/credit`

Returns the current account balance and how many SMS the balance can pay for.

**Response `200`**

```json
{
  "balance": 200,
  "remaining_sms": 20,
  "sms_price": 10,
  "currency": "Rial"
}
```

| Field | Type | Description |
|---|---|---|
| `balance` | integer | Current account balance, in the configured currency |
| `remaining_sms` | integer | Remained number of SMS user can send |
| `sms_price` | integer | Price of one SMS |
| `currency` | string | Configured currency |

**Errors**

| Code | When |
|---|---|
| `401` | `X-User-Id` missing or unknown |

---

## `POST /v1/credit/charges`

Adds credit to the authenticated user's account.

**Request body**

| Field | Type | Rules |
|---|---|---|
| `amount` | integer | Required, strictly greater than `0` |

```json
{
  "amount": 1000
}
```

**Response `201`**

```json
{
  "balance": 1200
}
```

`balance` is the account balance after the charge.

**Errors**

| Code | When |
|---|---|
| `401` | `X-User-Id` missing or unknown |
| `422` | `amount` missing, not an integer, zero, or negative |

---

## `POST /v1/normal`

Accepts a normal (bulk) SMS batch. The whole batch is validated and paid for up front, then queued.
Sending happens in the background; use the batch and message report endpoints to follow progress.

**Request body**

| Field | Type | Rules |
|---|---|---|
| `message` | string | Required, max `70` characters |
| `recipients` | array of strings | Required, `1` to `1000` items |
| `recipients.*` | string | 11 digits matching `^09\d{9}$`, e.g. `09121234567` |
| `reference` | string | Required. Client-side idempotency key, unique per user |

```json
{
  "message": "Simple SMS message",
  "recipients": ["09121234567", "09131234568", "09121234567"],
  "reference": "order-123"
}
```

Duplicate numbers inside `recipients` are removed before charging and inserting. Each unique
recipient gets exactly one message.

**Response `202`**

```json
{
  "batch_id": "0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b",
  "total_sms": 2,
  "duplicates_removed": 1,
  "total_cost": 20,
  "currency": "Rial"
}
```

| Field | Description |
|---|---|
| `batch_id` | Batch UUID used by the report endpoints |
| `total_sms` | Number of unique recipients (messages created) |
| `duplicates_removed` | Number of duplicate numbers dropped from this request |
| `total_cost` | Total cost of the batch |
| `currency` | Configured currency |

**Errors**

| Code | When |
|---|---|
| `401` | `X-User-Id` missing or unknown |
| `402` | Balance is lower than `total_cost`. Nothing will be sent (`{"message": "Insufficient balance."}`) |
| `422` | Any field fails validation |

**Idempotency**

The pair (`user_id`, `reference`) identifies a batch. Sending the same request again with the same
reference returns the original batch with the same `batch_id` and `202`; the account is not charged
twice. The same reference may be reused by a different user.

---

## `POST /v1/express`

Accepts a single-recipient, high-priority SMS. It is queued immediately with
retries across providers.

**Request body**

| Field | Type | Rules |
|---|---|---|
| `message` | string | Required, max `70` characters |
| `recipient` | string | Required, 11 digits matching `^09\d{9}$`, e.g. `09121234567` |
| `reference` | string | Required. Client-side idempotency key, unique per user |
| `expires_at` | string (date) | Optional, must be in the future (after the current time). When omitted, defaults to now + `120` seconds |

```json
{
  "message": "Express SMS message",
  "recipient": "09121234567",
  "reference": "otp-98765",
  "expires_at": "2026-12-05 12:03:00"
}
```

**Response `202`**

```json
{
  "batch_id": "0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b",
  "total_cost": 10,
  "currency": "Rial"
}
```

**Errors**

| Code | When |
|---|---|
| `401` | `X-User-Id` missing or unknown |
| `402` | Balance is lower than the SMS price. Nothing is persisted and no job is dispatched (`{"message": "Insufficient balance."}`) |
| `422` | Any field fails validation |

**Idempotency**

Same rule as `POST /v1/normal`: a repeated (`user_id`, `reference`) pair returns the original batch
and is charged only once.

---

## `GET /v1/batches`

Lists the authenticated user's batches, newest first. JSON:API collection.

**Query parameters**

| Parameter | Type | Description |
|---|---|---|
| `per_page` | integer | Page size. Default `20`, max `100`. Missing, non-numeric, zero, or negative values fall back to the default; larger values are clamped to the maximum |
| `cursor` | string | Opaque keyset cursor. Pass the value from `links.next` or `meta.next_cursor`; omit for the first page |

**Response `200`**

```json
{
  "data": [
    {
      "id": "0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b",
      "type": "batches",
      "attributes": {
        "reference": "order-123",
        "type": "normal",
        "text": "Simple SMS message",
        "recipients_count": 2,
        "total_cost": 20,
        "currency": "Rial",
        "created_at": "2026-12-05T06:33:14+00:00",
        "updated_at": "2026-12-05T06:33:14+00:00"
      },
      "links": {
        "self": "http://localhost/api/v1/batches/0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b",
        "messages": "http://localhost/api/v1/batches/0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b/messages"
      }
    }
  ],
  "links": {
    "first": null,
    "last": null,
    "prev": null,
    "next": "http://localhost/api/v1/batches?per_page=20&cursor=eyJjcmVhdGVkX2F0IjoiMjAy..."
  },
  "meta": {
    "path": "http://localhost/api/v1/batches",
    "per_page": 20,
    "next_cursor": "eyJjcmVhdGVkX2F0IjoiMjAy...",
    "prev_cursor": null
  }
}
```

`data` can be an empty array. `links.next` and `meta.next_cursor` are `null` on the last page.

**Errors**

| Code | When |
|---|---|
| `401` | `X-User-Id` missing or unknown |

---

## `GET /v1/batches/{batch}`

Returns one batch owned by the authenticated user, plus per-status message counts. JSON:API
resource.

**Path parameter**

| Parameter | Description |
|---|---|
| `batch` | Batch UUID |

**Response `200`**

```json
{
  "data": {
    "id": "0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b",
    "type": "batches",
    "attributes": {
      "reference": "order-123",
      "type": "normal",
      "text": "Simple SMS message",
      "recipients_count": 2,
      "total_cost": 20,
      "currency": "Rial",
      "created_at": "2026-12-05T06:33:14+00:00",
      "updated_at": "2026-12-05T06:33:14+00:00"
    },
    "links": {
      "self": "http://localhost/api/v1/batches/0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b",
      "messages": "http://localhost/api/v1/batches/0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b/messages"
    }
  },
  "meta": {
    "summary": {
      "status_counts": {
        "queued": 2,
        "processing": 0,
        "successful": 0,
        "failed": 0,
        "unknown": 0
      }
    }
  }
}
```

All five status keys are always present, with `0` when the batch has no message in that state.

**Errors**

| Code | When |
|---|---|
| `401` | `X-User-Id` missing or unknown |
| `404` | Batch does not exist, belongs to another user |

---

## `GET /v1/batches/{batch}/messages`

Lists the messages of one batch owned by the authenticated user, oldest first. JSON:API
collection.

**Path parameter**

| Parameter | Description |
|---|---|
| `batch` | Batch UUID |

**Query parameters**

| Parameter | Type | Description |
|---|---|---|
| `per_page` | integer | Same rules as `GET /v1/batches` |
| `cursor` | string | Opaque keyset cursor from `links.next` or `meta.next_cursor` |

**Response `200`**

```json
{
  "data": [
    {
      "id": "1",
      "type": "messages",
      "attributes": {
        "recipient": "09121234567",
        "type": "normal",
        "status": "failed",
        "failed_reason": "operator timeout",
        "sent_at": "2026-12-05T06:35:00+00:00",
        "expires_at": null,
        "created_at": "2026-12-05T06:33:14+00:00",
        "updated_at": "2026-12-05T06:36:00+00:00"
      }
    }
  ],
  "links": {
    "first": null,
    "last": null,
    "prev": null,
    "next": null
  },
  "meta": {
    "path": "http://localhost/api/v1/batches/0199a1b2-3c4d-7e8f-9a0b-1c2d3e4f5a6b/messages",
    "per_page": 20,
    "next_cursor": null,
    "prev_cursor": null
  }
}
```

| Field | Type | Description |
|---|---|---|
| `id` | string | Numeric message id, serialized as a string |
| `recipient` | string | Destination number |
| `type` | string | `normal` or `express` |
| `status` | string | `queued`, `processing`, `successful`, `failed`, or `unknown` |
| `failed_reason` | string or `null` | Set when the message failed |
| `sent_at` | ISO 8601 or `null` | Time the message was handed to (or attempted with) the operator |
| `expires_at` | ISO 8601 or `null` | Express only: deadline after which the message is not sent |
| `created_at` | ISO 8601 | Row creation time |
| `updated_at` | ISO 8601 | Last status update time |

**Errors**

| Code | When |
|---|---|
| `401` | `X-User-Id` missing or unknown |
| `404` | Batch does not exist, belongs to another user |

---

## Message statuses

| Status | Meaning |
|---|---|
| `queued` | Accepted and charged, waiting to be sent |
| `processing` | Is sending and handing to the operator |
| `successful` | The operator accepted the message |
| `failed` | The operator rejected the message, the express deadline passed, or no provider could be reached. The deduction for those messages is refunded and `failed_reason` is set |
| `unknown` | A normal-SMS call timed out, so the operator may or may not have received it. Later report will update the status to  `successful` or `failed` |

Known `failed_reason` values include `express_expired`, `express_timeout`, `express_unavailable`,
and operator rejection strings in the form `<error_code> - <error_message>`.
