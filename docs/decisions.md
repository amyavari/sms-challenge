# Decisions and assumptions

The API is in [api.md](api.md) and the flows are in [diagrams](diagrams/). This file is the short
version of what I assumed and why I made the main choices.

## What I assumed about operators

The brief does not name the operators or their API contracts, so these are my guesses:

- **One interface, several providers.** The brief does not say which operators to use, so routing
  by number prefix is not built. All providers sit behind the same simple contract.
- **A provider call carries a chunk.** I assumed providers receive messages as chunks of
  `recipient => text` pairs. Sending 100M per day (about 1,100 per second) is not realistic with one
  call per SMS, and the real provider limit is unknown.
- **The provider returns one result per chunk.** I assumed the provider reports success or failure
  for the whole chunk, not for each number. The challenge only mentions delivery to the provider as
  the SLA.
- **A provider can report a chunk status later.** I assumed the provider has an API to report the
  status of a chunk after a timeout.

## Main decisions

- **Express uses a different route.** The operator contract has a dedicated method for normal and express messages. I assumed:
    - We use a different number for express messages, so it can be blacklisted as well.
    - We keep that number only for express messages, so users do not block it.
    - We avoid using the line's capacity for normal messages and keep spare capacity for express.
    - The operator might have a dedicated API with a better SLA for express messages.
- **Express has a strict, short timeout.** Because the SLA for delivery is important, the real provider class will use a strict timeout, so we can switch to another operator quickly and meet the SLA.
- **Each provider has a calls/second limit.** In the plan (not implemented due to lack of time), we assumed each provider has a rate limiter, so normal messages use at most 70% of that capacity and we always keep free room for express messages.
- **No extra packages.** For the fair queue and circuit breaker, there are packages, but in this challenge I decided to implement simple versions myself. The reasons for using as few packages as possible:
    - The vulnerability each package brings into production code.
    - The bottleneck each package creates when we need to upgrade the main language or main package versions.
    - A package should be checked, tested, and well maintained before we use it in production.
    - We do not have these concerns with development-only packages.
- **404 Not Found over 403 Forbidden.** To increase security, if a user does not have permission for a resource, we return 404 instead of 403, as if the resource does not exist for that user.
- **Accept or fail the whole batch at once.** For normal messages, if there is not enough balance, the whole request is rejected. This makes it easy for users to manage messages on their side.
- **Safe retry by `reference`.** Due to connection errors, users might not receive the response. I take a unique `reference` from the user, so on the next try I can return the previous response instead of charging the user and sending the messages twice. Hashing the body was rejected because the same text to the same list can be a real second request.
- **Refund failed chunks and keep a ledger.** The customer should not pay for an SMS that was never handed over.
- **Lazy dispatching of jobs.** For each normal batch, only one job is dispatched at first, and the next job is dispatched after the current one finishes. This leaves room for other customers' messages to be sent in between, so customers do not wait too long after a heavy bulk.
- **Express uses EWMA latency + weighted random, with failover.** The fastest provider gets most traffic, but every provider keeps getting samples. A failure is recorded as 5 seconds, so a bad provider loses weight quickly.
- **No circuit breaker.** With a 5-second EWMA penalty for timeouts, we did not implement a circuit breaker for now.
- **Normal SMS uses the default provider, with no EWMA.** I kept the normal job simple for now: just one provider. It could use EWMA as well.
- **Redis + AOF for cache.** The EWMA and queues should survive a restart.
- **Dedicated workers for express jobs.** We assumed multiple workers on the queues, with dedicated workers just for express jobs. Those workers do not use their capacity for normal messages, and in the normal workers express jobs have capacity and higher priority as well

    ```bash
    php artisan queue:work --queue=express
    php artisan queue:work --queue=express,normal
    ```

- **Laravel Horizon.** To scale workers on demand, we can use and configure Laravel Horizon. (Not implemented.)
- **PostgreSQL TimescaleDB hypertable.** At 100M rows/day, we used PostgreSQL with a TimescaleDB hypertable so that the messages table is automatically partitioned for faster queries.
- **Cursor pagination.** Deep pages stay fast.
- **Express job dispatching.** To send express messages fast, we dispatch a job after each message is received, but only if there is no other express job in the queue. The job processes messages as a chunk, not one by one. This way, when the queue is empty, no jobs keep our workers busy.

## What I left out

The short list is in [remaining-features.md](remaining-features.md).
