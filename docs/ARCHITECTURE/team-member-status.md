# Team member status

The custodian Team list and the organisation Delegates list show each member's account
status and when it last changed. Both come from the member's invite in `pending_invites`.
Neither is a column on the member.

## Endpoints

| Endpoint | Members |
| --- | --- |
| `GET /api/v1/custodians/{id}/custodian_users` | Custodian team members (`custodian_users`) |
| `GET /api/v1/organisations/{id}/delegates` | Organisation users who are not the SRO |

Each member has:

| Field | Values |
| --- | --- |
| `invite_status` | `PENDING` (invited, not yet registered), `COMPLETE` (registered), or `null` (not invited) |
| `status_changed_at` | When the invite was accepted, else when it was last sent, else when it was created. `null` if not invited. |

## Which invite counts

The `withTeamInviteStatus` query scope (`App\Traits\TeamInviteStatus`, used by `User` and
`CustodianUser`) adds both fields. Each endpoint passes it the invites that belong to one
member:

- **Custodian team member:** invites to the user whose `custodian_user_id` is the member.
  `POST /custodian_users/invite/{id}` sets that link when it creates the unclaimed user.
  Invites with an `organisation_id` are excluded, because they are to an organisation or
  project, not to the team.
- **Delegate:** the user's invites to this organisation. Invites with a `project_id` are
  excluded: they are sponsorship requests about a project, and are marked `COMPLETE` when
  the sponsorship is decided, not when the delegate registers.

If the member has more than one such invite, a `COMPLETE` one wins over a `PENDING` one,
then the newest wins. The `COMPLETE` rule matters because registering
(`AuthController::acceptInvite`) completes the user's oldest invite. A member who was
invited twice and then registered still has a newer `PENDING` invite, and would otherwise
show as invited.

## Life cycle

1. `POST /custodian_users` creates the team member. It has no invite yet, so both fields are `null`.
2. `POST /custodian_users/invite/{id}` creates an unclaimed user and a `PENDING` invite.
   Resending the invite updates `invite_sent_at`.
3. The user verifies their email in Keycloak, signs in, and the portal calls
   `POST /auth/register`. That sets the invite to `COMPLETE` and sets `invite_accepted_at`.

## Not supported

Removing a team member deletes the `custodian_users` row, so there is no "Left" status.
