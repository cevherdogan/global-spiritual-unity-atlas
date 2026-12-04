# Atlas membership and access plan

## Product boundary

The atlas's recovered source archive, map, comparison method, and current twelve-entry index remain open to everyone. Paid access would fund research workflow tools and collaboration, never access to community-specific sacred knowledge or material that should remain restricted by its source community.

## Roles and entitlements

Roles describe what an account may do; subscription entitlements describe which product features it has paid for. A successful payment must never grant editorial or administrative authority.

| Role | Assigned by | Permissions |
| --- | --- | --- |
| Visitor | No account | Read and search public atlas and preserved archive |
| Member | Account signup | Base authenticated role; private features still require a matching active plan |
| Researcher plan holder | Active Researcher plan entitlement | Create private research collections and notes; this is an entitlement, not a separately assignable role |
| Editor | Explicit grant through a server operator command | Review attributed draft annotations; cannot publish without approval |
| Admin | Explicit grant through a server operator command | Manage role assignments; no web route may grant admin or editor |

Every protected operation is checked on the server. The browser may hide unavailable controls for clarity, but it is never the authority. Log role grants and revocations; deny by default. Editors and admins are never purchasable tiers.

## Subscription tiers

| Plan | Price | Included |
| --- | --- | --- |
| Explorer | Free | Public atlas, map, search, comparison method, and archive |
| Member | TBD | Explorer plus private saved reading paths |
| Researcher | TBD | Member plus private research collections and notes |

No price is set and no subscription can be purchased in this release. The Stripe button is a placeholder only. Research contributions remain drafts until editorial review, and no plan enables claims that imply equivalence or contact without evidence.

## Conversion funnel

1. Discover the public atlas and explore without a login wall.
2. Invite visitors to save a reading path after meaningful engagement.
3. Explain Member and Researcher features with a transparent comparison.
4. Create an account and choose a plan to express interest.
5. Show a checkout placeholder; no card details are collected and no payment is taken.
6. Later, grant entitlements only after verified server-side billing events; handle renewals, cancellations, refunds, and failed payments.
7. Onboard with a short interest selection and a first saved path.
8. Bring members back with useful new source collections; email updates remain opt-in and are not collected in this release.

## Implementation and limits

The site uses PHP sessions and SQLite for accounts, role assignments, plan interest, and private data. A private directory outside the public document root holds the database and server-generated app key. Paid tiers are entitlement-gated on the server, but remain unavailable while Stripe is only a placeholder. The public atlas and recovered archive remain open.
