# Remaining features and known gaps

These are the things I did not have time to implement.

- **Normal status report.** `ReportNormalChunkStatusJob` is still a TODO.
- **Logs.** Each new feature should log its workflow so we can monitor the status. Due to lack of time, there are no `info` logs.
- **Prune command.** To avoid the database getting too heavy, we need to prune old messages after a configured time. We can add an Artisan command and a cron job to run it during idle hours, such as 3–4 AM. PostgreSQL has a `drop_chunks` method that makes this faster.
- **Provider rate limiter.** Per-provider counters in Redis: normal up to 70%, express up to 100% of the total. Planned.
