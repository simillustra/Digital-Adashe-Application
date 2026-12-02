# Digital Adashe Cooperative — AI-Assisted Development Starter

Member-owned cooperative platform that digitises Nigeria’s traditional adashe (ajo/esusu) savings system with automated 2×8 binary boards, optional referrals, and auto-reinsertion.

This kit is ready for **gated, phase-by-phase AI coding**. Do not ask an AI to build the whole platform in one prompt.

---

## Quick start

1. Unzip this folder and open it in your editor / AI coding tool.
2. Put all PRD `.docx` files into `docs/` (see `docs/README.md`).
3. Read `PROGRESS.md` — this is your single source of build status.
4. Open `AI_PROMPTS/MASTER_PROMPT.md`.
5. For each session: paste **GLOBAL** + **one PHASE** block only.
6. Attach only the PRDs listed for that phase.
7. When the AI finishes, run the Evidence Gate in `PROGRESS.md` yourself.
8. Only move to the next phase when the current phase is `PASSED`.

---

## Recommended phase order

```
0 Foundation
→ 1 Database
→ 2 Auth / Identity / KYC
→ 3 Board Contribution + Placement
→ 4 Progression / Payouts / Reinsertion   ← HARD GATE (L9 math)
→ 5 RBAC + OpenAPI freeze                 ← tag api-v1.0
→ 6 Admin Web (Angular 20)
→ 7 Member Web (Angular 20)
→ 8 Mobile (Ionic 8 + Capacitor)
→ 9 Hardening / E2E / Security
```

---

## Folder map

| Path | Purpose |
|------|---------|
| `AI_PROMPTS/` | Master prompt + one file per phase (copy-paste ready) |
| `docs/` | Place all PRD Word docs here |
| `backend/` | PHP 8.3+ API (Phases 0–5, 9) |
| `admin-web/` | Angular 20 admin console (Phase 6) |
| `member-web/` | Angular 20 member web (Phase 7) |
| `mobile/` | Ionic 8 + Capacitor (Phase 8) |
| `PROGRESS.md` | Checklists, evidence gates, status dashboard |

---

## Critical business constants (never “simplify”)

| Constant | Value |
|----------|------:|
| Contribution per BC | ₦5,000 |
| Reinsertion fee | ₦5,000 |
| L2 referral (if HasReferred=1) | ₦1,250 |
| L3 | ₦7,500 |
| L4 | ₦5,000 |
| L5 | ₦15,000 |
| L6 | ₦12,500 |
| L7 | ₦62,500 |
| L8 | ₦62,500 |
| L9 gross | ₦375,000 |
| L9 net (after fee) | ₦370,000 |

---

## Naming conventions

- **Tables:** `snake_case`
- **Columns & JSON fields:** `PascalCase`
- **Money:** `DECIMAL`
- **Auth:** JWT access (~15m) + refresh (~30d)
- **Notifications:** `NotificationAdapterInterface` → default `PhpMailAdapter` (PHP `mail()` + inline HTML)

---

## How to run a phase with an AI

```text
We follow the gated Digital Adashe programme.
Current phase: PHASE X only.

[Paste GLOBAL block from AI_PROMPTS/MASTER_PROMPT.md]
[Paste the PHASE X block from AI_PROMPTS/PHASE_XX_....md]

Attach only the PRDs listed for this phase.
When done, produce Evidence Gate artifacts so PROGRESS.md can be updated.
If a PRD conflicts with convenience, follow the PRD.
Do not start Phase X+1.
```

---

## After Phase 5

- Freeze `openapi.yaml` and tag `api-v1.0`.
- Generate TypeScript clients from that file for Admin, Member Web, and Mobile.
- Do not let UI phases rewrite domain rules.

---

*Office of the CEO · Digital Adashe Cooperative · Co-operative Societies Act 1993*
# Digital-Adashe-Application
