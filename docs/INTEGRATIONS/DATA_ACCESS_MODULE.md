# HDR UK Data Access Module

Researchers complete data access requests for their projects in the HDR UK Data Access Module (DAM). On a project's
page, **Data Access Request** opens the researcher's requests for the project inside SPR: straight into the one in
progress if there's exactly one, otherwise a list of them all (including withdrawn and decided ones), with **Start a new
request** when none is in progress.

Custodian users review and decide on them in SPR too: **Data access requests** in the custodian profile shows the
custodian's queue, and each application with its answers, messages, reviewers and decision, from the DAM. What they can
do there follows their SPR permissions (below).

The forms, reviews and decisions all live in the DAM. SPR signs people in, says what they may do, and says which
project and custodians a request is for.

Setting up the DAM side, and the whole flow, is described in the DAM API repo:
`data-access-module-api/docs/INTEGRATIONS/SAFE_PEOPLE_REGISTRY.md`.

## What SPR does

| Endpoint | Who | What |
|---|---|---|
| `POST /api/v1/projects/{id}/data_access_request` | Researchers on the project | Signs the researcher in to the DAM. Returns a short-lived DAM session token, the project's dataset ids (the embedded list shows the applications naming them) and the uuids of their applications still in progress, newest first: `{token, expires_at, dataset_ids, in_progress}`. Creates nothing |
| `POST /api/v1/projects/{id}/data_access_request/applications` | Researchers on the project | Starts a new application, addressed to the project's custodians: `{application_uuid}` (201). 409 while one is in progress |
| `POST /api/v1/data_access_module/session` | Any signed-in user | A fresh DAM session token: `{token, expires_at}`. The form asks for one when its token is about to expire |
| `POST /api/v1/data_access_module/custodian_session` | Custodian users | A DAM session on their custodian (as a DAM team), with the permissions below: `{token, expires_at, team_id, settings}`. Also used to refresh it. Anyone else gets 403 |
| `POST /api/v1/data_access_module/custodian_settings` | `CUSTODIAN_ADMIN` | A one-time link (`{url}`) that signs them in to the DAM web app at their custodian's application form templates |

- **Who's on a project:** a `project_has_users` row with the user's registry digital identifier. Anyone else gets 403,
  and the DAM isn't called.
- **Custodians:** each of the project's custodians is a DAM team with the same id. SPR registers their names with the
  DAM on every request. A project with no custodians gets 400.
- **Finding the applications again:** each names one dataset per custodian, `spr-project-{project}-custodian-{custodian}`.
  SPR, and the embedded list, find the researcher's applications by those ids (`dataset_id[]=…`, any of them).
- **In progress:** a draft, or submitted and not yet decided (including when custodians have asked for changes). A
  researcher has at most one at a time per project. Once it's withdrawn or decided they can start a new one, and the old
  one stays in the list, read-only. Starting one checks and creates under a cache lock
  (`dam-start:{project}:{user}`, 60s), so two starts at once (a double click) get one application and a 409. The lock
  is only shared between API instances when `CACHE_DRIVER` is shared (e.g. `redis`); with `file` it's per instance.
- **Errors:** 503 when the DAM isn't configured. 502 when the DAM refuses or can't be reached. The researcher sees the
  DAM's own message only for its business-rule 4xx refusals (for example, a custodian has no published template).
  For 401/403 (SPR's client credentials or permissions are wrong) and 5xx they see a generic message, and the DAM's
  status and message are logged as a warning instead, since they can carry internals.

### What custodian users can do

SPR is the authority: `app/Services/DataAccessModule/CustodianAccess.php` turns a custodian user's SPR permissions into
DAM permissions on their custodian, and the DAM enforces them.

| SPR custodian user | In the DAM |
|---|---|
| Any custodian user | Reviews: sees the custodian's requests, comments, and messages applicants |
| `CUSTODIAN_APPROVER` | Also decides (approve, reject, ask for changes) and assigns reviewers |
| `CUSTODIAN_ADMIN` | Also sets up the custodian's application form and notifications, from **DAM settings** (opens the DAM web app, signed in) |

Nobody in SPR can change what all SPR custodians share in the DAM's `spr` tenant: the question bank, email templates,
theme and webhooks. HDR UK staff manage those as DAM super users.

Code: `app/Http/Controllers/Api/V1/DataAccessRequestController.php` and `app/Services/DataAccessModule/`. Tests:
`tests/Feature/DataAccessRequestTest.php` and `tests/Feature/DataAccessModuleCustodianTest.php`, which fake the DAM at
the HTTP level.

The client secret stays in the API. The browser only receives session tokens for the signed-in researcher, which
expire after 15 minutes.

## Configuration

| Setting | |
|---|---|
| `DAM_API_URL` | The DAM API, e.g. `http://localhost:5100` (the SDK adds `/api/v1`) |
| `DAM_CLIENT_ID` / `DAM_CLIENT_SECRET` | From `php artisan tenants:client spr "…"` in the DAM. Keep the secret in your secret store |
| `DAM_TENANT` | The DAM tenant, `spr` |
| `DAM_WEB_URL` | The DAM web app, for the custodian admins' settings link, e.g. `http://{tenant}.dam.localhost:5000`. Without it, the link returns 503 |

Leave them empty to turn the feature off.

The DAM PHP SDK isn't published yet, so a copy is installed from `packages/data-access-module-sdk` (see its README).

## The web app (speedi-as-web)

- `src/organisms/DataAccessRequest`: the button, shown under the project's status on researchers' project pages, and
  the dialog with the DAM's screens (`DataAccessRequestScreens`): the project's list (`MyApplications` limited to the
  project's dataset ids) and the form. The form's "Back to my applications" returns to the list, which is checked
  again so **Start a new request** appears after a withdrawal.
- `src/app/actions/data_access_requests`: the three calls above.
- The DAM's screens come from `@hdruk/data-access-module`. It isn't published yet, so it's installed from
  `packages/hdruk-data-access-module-<version>.tgz`, a build of the DAM web repo's `embed/` package (`npm run build:embed`
  then `npm pack` in `embed/`).
- `src/organisms/CustodianDataAccessRequests`: the custodians' **Data access requests** tab
  (`/data-custodian/profile/data-access-requests[/{uuid}]`), with the DAM's `TeamApplications` and `TeamApplication`.
  DAM links become these SPR URLs.
- `src/app/[locale]/(logged-in)/dam/[...path]`: opens links from DAM emails in SPR (see below).
- `NEXT_PUBLIC_DAM_API_URL` (the DAM API's public URL, including `/api/v1`) and `NEXT_PUBLIC_DAM_TENANT` (`spr`).
  Without the URL, the button and the tab are hidden.

### Links in DAM emails

The DAM emails researchers and custodians when something happens (for example, a request is submitted or decided). Set
the `spr` tenant's **web URL** in the DAM admin console to SPR's `/en/dam` (locally `http://localhost:3000/en/dam`), and
those links open in SPR, after signing in: custodians' at the application, researchers' at their projects.

## Data protection

Opening a request sends the researcher's SPR user id, name and email address, and the project's custodian ids and
names, to the DAM, which stores them with the application. Opening **Data access requests** as a custodian user sends
their SPR user id, name, email address and custodian to the DAM, which records them against what they do (comments,
decisions, assignments). This is a new flow of personal data between HDR UK
services: include it in the DPIA and records of processing before it is used with real researchers. This is not legal
advice.
