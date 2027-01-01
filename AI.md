# How I used AI

## Tools

- **Claude Code (Claude Opus 5.6)** wrote most of the code, tests and documentation, and ran most of the commands. I directed the work step by step and made the design decisions below.
- **Laravel Boost** gave Claude Code access to Laravel 13 documentation and coding guidelines.

## Decisions I made

- Moved the validated profile data class to `app/DTOs`, and kept response parsing inside `ProfileFetcher` instead of adding a separate class.
- Committed the failing tests before the fix, so that Git shows the reproduction first.
- Tried a table for profile change history, then dropped it because the task doesn't need it and it added complexity.

## Incorrect suggestions caught

| Suggestion | What was wrong | How it was caught |
|---|---|---|
| Set `maxRetries: 0` on the SDK client to turn off its retries | The SDK ignores that setting on the client and still made 3 requests. The setting only works when passed with each request | Counting requests against a fake upstream |
| Delay an account's jobs by 1–3 seconds when it is at its limit | The healthy account got slower than with the broken code (8.7s against 4.7s), because workers sat idle. All tests passed | Running the two-account workload |
| Restart Horizon with `horizon:terminate` from the app container | Horizon runs in its own container, so the command found nothing to terminate. Only its workers restarted | Reading the command's output during the Horizon test |
| Describe `revision` as if the live API returned it | The live API has no such field; only the task's example responses do | I compared the explanation with the real response |

Testing also found two SDK problems that the code now works around: 429 and 500 responses were reported as connection errors, and an empty HTTP 500 body crashed the SDK with a JSON error.

## What was checked

Claude Code ran these checks. The README has the main results.

- All 56 automated tests, including the 10 that failed before the fix
- Live fetches of `madison420ivy`, including the stored row
- The broken and fixed workloads
- One scheduled live refresh of `madison420ivy` through Horizon
- Concurrent writes on MySQL, and a worker killed right after its database write
- A search of the application log for the API key, which found none

I checked these myself:

- The generated code, including the `profiles` table schema
- How `revision` is handled, since it exists only in the task's example responses and not in the live API

## Not verified

- Retries, rate limits and crashes under Horizon. It has only run one successful job; the workload and crash test used `queue:work`.
- The setup steps on a clean machine.
- Recovery if Redis, MySQL or a whole server fails.
- Handling of a real rate limit from the live API. Every 429 came from a fake upstream.
- Behaviour at anything close to 50 million jobs a day. The figures in the README are estimates.
