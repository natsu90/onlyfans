# OnlyFans profile fetch service

A small Laravel 13 service that fetches OnlyFans profiles, stores them, and refreshes them with queued jobs. It reproduces an upstream incident that wiped profile data while every job reported success, and fixes it.

**Result for the same 40-job workload:** the broken handler left 0 of 40 profiles correct. The fixed one left 40 of 40 correct.

## Setup

You need Docker and an [OnlyFansAPI](https://onlyfansapi.com) key. The tests and the workload don't need a key.

```bash
cp .env.example .env      # set DB_PASSWORD and ONLYFANSAPI_API_KEY
docker run --rm -v "$PWD":/app -w /app composer:latest composer install --ignore-platform-reqs
vendor/bin/sail up -d
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate
vendor/bin/sail restart horizon
```

| To do this | Run |
|---|---|
| Fetch and store the profile | `vendor/bin/sail artisan profiles:fetch madison420ivy` |
| Skip the API's cache (may cost credits) | `vendor/bin/sail artisan profiles:fetch madison420ivy --fresh` |
| Run scheduled refreshes | `vendor/bin/sail artisan schedule:work` |
| Run the tests | `vendor/bin/sail artisan test --compact` |
| Reproduce the incident | `vendor/bin/sail artisan workload:run broken` |
| Show the fix | `vendor/bin/sail artisan workload:run fixed` |

Horizon runs in its own container, with a dashboard at `/horizon`. After a code change, run `vendor/bin/sail restart horizon`. Running `horizon:terminate` from the app container doesn't stop it, because Horizon only looks for processes in its own container.

## How it works

```
profiles:schedule-refreshes (every minute)
  -> RefreshProfileJob      queue rules: retries, delays, account limits
    -> RefreshProfile       data rules: record the attempt, save only valid, newer data
      -> ProfileFetcher     calls the API and validates the response
```

`profiles:fetch` calls `RefreshProfile` directly, so it follows the same data rules.

- **Full profile:** name, bio, location, website, images, price, verification, join date, likes and post counts have their own columns. The full profile object is kept in `payload`.
- **Memory:** a live fetch peaked at 42.5 MB, including Laravel. The scheduler reads due profiles 500 at a time.
- **Search:** Scout's database driver searches username, name, bio and location.

## The failure

The upstream moved `likes` from the top level into a `profile` object, and sometimes returned HTTP 429 without `Retry-After` or HTTP 500 with an empty body. The handler treated a missing value as zero and marked every response as a successful refresh.

Starting from a valid profile with 120,000 likes at revision 10:

| Upstream response | Broken handler stored | Fixed handler |
|---|---|---|
| New format, 121,000 likes | 0 likes | 121,000, revision 11 |
| 429, or 500 with an empty body | 0 likes, no revision | Keeps 120,000, records the failure |
| Likes missing or not a number | 0 likes | Keeps 120,000, records the failure |
| Likes of -1 | -1 likes | Keeps 120,000, records the failure |
| Revision 10 arriving after 11 | Went back to 120,000 | Keeps 121,000 |

In every case the broken job finished normally, which is why the workers looked healthy.

**Evidence:** commit `aa23491` contains the faulty handler, with 10 tests failing because of it. Commit `a81bf9b` contains the fix. The faulty handler is kept in `BrokenRefreshProfile`, and `BrokenRefreshProfileTest` records what it does.

## The fix

### Protecting the data

- **Validation comes first.** Both incident formats and the live API format are accepted. Missing, negative or non-numeric likes are rejected; an explicit zero is valid.
- **Failures never touch profile data.** `last_attempted_at`, `last_refreshed_at`, `last_failed_at` and `last_failure_reason` are separate columns.
- **Old responses can't win.** The saved row is locked, compared and updated in one short transaction. The lock is taken after the API call, so a slow upstream never holds it.
- **No duplicates.** `username` has a unique index, and only one job per profile can be queued at a time.
- **Schedule.** Profiles above 100,000 likes refresh every 24 hours, and all others every 72. A due profile is claimed for an hour before its job is queued, so pending work isn't scheduled again.

**Revision and the live API:** the live API sends no `revision`; only the exercise's responses do. Live data is ordered by `observed_at` instead: the time the API cached it, or the time we received it. I don't generate a revision when a response arrives, because a late, old response would then get the highest number.

### Keeping the queue moving

| Failure | What happens | Limit per job |
|---|---|---|
| 429 | Pauses the whole account. Uses `Retry-After` if sent, otherwise a randomized delay that doubles each time | 10 |
| 5xx | Retries that job after a randomized, doubling delay | 5 |
| Timeout or connection error | Same, with fewer tries because each one holds a worker | 3 |
| 404 | Stops, and checks again after 72 hours | 1 |
| Other 4xx, or an invalid response | Stops; the scheduler tries again within about an hour | 1 |

Delays start at 10 seconds and stop growing at 5 minutes. Every job also has a 6-hour deadline.

**Account isolation:** an account is the customer whose jobs and rate limit are shared. Each account can run at most 2 jobs at once, below the 3 local workers, so one account can't occupy them all. While an account is paused, its jobs go back to the queue without calling the API.

**Timeouts** must stay in this order:

```
HTTP request 15s < job 30s < worker 60s < Redis retry_after 90s
```

Redis hands a job to another worker once `retry_after` passes. Because the job is stopped well before that, two workers shouldn't process the same attempt. If it happens anyway, the row lock and the revision check still protect the data.

**Logs:** job log lines carry the account, profile, job ID and attempt. SDK exceptions include the API key header, so only a short reason such as `HTTP 429` is logged or stored.

## Before and after

`workload:run` queues 30 jobs for a `busy` account and then 10 for a `steady` one. It uses 3 workers, 150 ms per call, a 6-second rate limit on `busy`, and one empty HTTP 500 for `steady`. It uses a fake upstream and never calls the real API. Retry delays are shortened to 2–4 seconds so that it finishes quickly.

| | Broken: busy | Broken: steady | Fixed: busy | Fixed: steady |
|---|---|---|---|---|
| Marked refreshed | 30 of 30 | 10 of 10 | 30 of 30 | 10 of 10 |
| **Stored data correct** | **0 of 30** | **0 of 10** | **30 of 30** | **10 of 10** |
| Likes wiped to 0 | 30 | 10 | 0 | 0 |
| API calls per successful refresh | None succeeded | None succeeded | 1.20–1.27 | 1.10 |
| Oldest waiting job | 4.6s | 5.3s | 11.9–13.1s | 3.8–4.5s |

These are from one broken run and two fixed runs. The busy account waits longer after the fix because its jobs now wait for the rate limit to clear instead of saving zeros. The steady account finishes while the busy one is still limited.

## Tests and checks

All 56 tests pass (264 assertions). They cover the response formats, failed requests, duplicate runs, an older response arriving last, the schedule, retry limits and account isolation. They use SQLite and a fake upstream, so I also checked these on MySQL and Redis:

- **Concurrent writes:** 8 processes wrote 80 shuffled revisions to one profile, 10 times. The broken handler ended with wrong data in 9 of 10 rounds, the fixed one in 0 of 10. Some processes started late, so this is good evidence rather than proof.
- **Worker crash:** I killed a worker with `SIGKILL` right after its database write. Redis gave the job to a second worker as attempt 2, which left one profile, correct data and an empty queue, at the cost of one repeated API call.

The crash test shows that replaying a job after its write is safe. It doesn't cover Redis or MySQL failing, losing a whole server, or a crash at any other point. Both checks used one-off scripts that are not in the repository.

## The next scaling limit

50 million jobs a day is about 579 a second on average. These are estimates from that figure, not measurements:

| If | Then |
|---|---|
| Retries stay near 1.25 calls per refresh | About 725 API calls a second |
| A job takes 1 second | About 580 jobs running at once, before any peak |
| Each worker uses about 45 MB | About 26 GB of memory for those workers |
| Each refresh makes at least 2 profile updates | About 1,160 updates a second |

**What I would measure:** peak arrivals per minute, job duration (p50, p95, p99), jobs running at once, API calls per successful refresh, MySQL write latency and lock waits, Redis memory and commands per second, upstream 429s and quotas, and the share of jobs from the largest accounts.

**Likely bottleneck:** the single shared queue. When an account is at its limit, workers still pick up its jobs only to put them back. With 40 jobs that costs little. With a million waiting jobs from one account, workers would spend much of their time moving them around. The upstream's own rate limits may be the hard ceiling, and more workers wouldn't help with that.

**Evidence to collect:** jobs put back compared with API calls made, per account, and queue wait per account. Jobs put back for a paused account are logged today; those put back because the account is at its limit are not, so I would add that counter first.

**First change:** give the largest accounts their own queues and Horizon supervisors. After that, queue only as many jobs per account as it can run, and keep the rest in the database.

## Production plan

**First 15 minutes**
1. Compare `last_refreshed_at` with the data: look for likes that dropped to 0 and for revisions that are empty or went backwards. Don't rely on completed job counts.
2. Capture a few raw upstream responses and compare them with the expected format. Check the rate of 429s and 500s by account.
3. Pause profile refreshes. Stale data is better than wiped data.
4. Check the oldest waiting job by account to find the one delaying the others.

**Rollout**
1. Run the new parser on captured responses without saving anything.
2. Back up the `profiles` table and deploy to one worker, limited to a few accounts.
3. Compare stored data with upstream, then increase to 10%, 50% and 100%.
4. Refresh the damaged profiles gradually, within each account's limit.

**Roll back if** any valid profile is overwritten with zero or older data, rejected responses rise for a format we should accept, or the oldest waiting job keeps growing for healthy accounts. Roll back by pausing refreshes, not by returning to the broken handler, which would damage more data.

**Recovered when** likes match upstream for a sample of profiles, no new likes drop to zero, the oldest waiting job is falling for every account, and calls per successful refresh are back to normal, all held through at least one full 24-hour refresh cycle.

## Known limits

- **Ordering live data is approximate.** If two uncached requests overlap, the one that arrives last looks newer. The next refresh corrects it.
- **Scheduled refreshes accept the API's cached copy**, which was up to 17 hours old in my runs. Asking for fresh data each time may cost credits.
- **Only the latest state is kept.** A bad value that passed validation could only be fixed by refreshing again.
- **Horizon has only been tested with one job:** a scheduled live refresh of `madison420ivy`, which succeeded on its first attempt in 3 seconds. The workload and crash test used plain `queue:work` processes with the same job class.
- **All accounts share one API key**, and scheduled jobs all belong to one `default` account unless the profile has another.
- **There is no web page for profiles.** I put the time into data safety and queue recovery, since the task said a UI is optional.
- **The setup steps have not been tested on a clean machine.**

## Time spent

About 12 hours, including setup. That is over the 6–7 hours allowed.
