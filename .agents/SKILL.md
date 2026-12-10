---
name: foodhub-pos-design
description: Design, audit, and implement FoodHub PH restaurant POS and self-service kiosk interfaces for small Philippine food businesses. Use for quick-service restaurant wireframes, touchscreen cashier checkout, customer kiosks, QR menus, table ordering, kitchen displays, pickup queues, loyalty rewards, business onboarding, customizable tenant branding, responsive layouts, accessibility reviews, and Laravel Blade, Livewire, Alpine.js, Tailwind CSS or Supabase-backed frontend implementation. Translate Jollibee-like fast-food ordering conventions into original branded interfaces without copying proprietary assets. Accept screenshots, requirements, existing repositories, or screen descriptions; produce design specifications, interactive prototypes or integrated code as requested. No external connectors required.
---
# FoodHub POS design

## Workflow
1. Identify role, device, business type, screen, desired output and existing project constraints. Inspect supplied screenshots and repository before proposing changes. Ask only for missing decisions that block work.
2. Map entry, primary task, confirmation, failure and recovery. Keep cashier, public kiosk, mobile customer, kitchen and owner navigation separate.
3. Apply tenant branding and quick-service patterns in [design-system](references/design-system.md). Never copy Jollibee logos, mascots or exact screen artwork. Use original or licensed food photography.
4. Load relevant screen references below. Produce a labeled wireframe with layout, component behavior, data needs, responsive rules and all relevant states. For implementation requests, also integrate working components into existing routes and layouts; do not replace unrelated code.
5. Follow [Laravel implementation](references/laravel.md) and [component library](references/component-library.md). Distinguish demo data from persisted data and simulated payments from verified payments.
6. Review [accessibility](references/accessibility.md), [responsive design](references/responsive-design.md) and [quality checklist](references/design-quality-checklist.md). Run available build, feature and browser tests; report untested items and assumptions.

## Screen references
- [Cashier POS](references/cashier-pos.md): fast checkout, cash handling, order editing.
- [Customer kiosk](references/customer-kiosk.md): touch-first ordering, modifiers, session reset.
- [Restaurant ordering](references/restaurant-ordering.md): table QR, mobile ordering, order lifecycle.
- [Kitchen display](references/kitchen-display.md): preparation tickets and pickup queue.
- [Loyalty rewards](references/loyalty-rewards.md): membership, points and redemption.

## Non-negotiable rules
- Use PHP currency formatting, Asia/Manila display time, and configurable tax/discount rules; never assume VAT registration or legal invoice compliance.
- Keep price, stock, eligibility, permissions and payment verification authoritative on the server. Never trust client totals or tenant IDs.
- Keep payment and fulfillment states separate. Prevent duplicate submissions and duplicate points awards.
- Allow guest checkout; never require loyalty registration to order. Do not expose customer identities on public displays.
- Support six food profiles: restaurant/eatery, cafe/milk tea, carinderia/stall, bakery, fast food/snacks, home-based food business. Enable only relevant features.
- Return a concise implementation summary, changed files, verification results and remaining gaps. Do not claim a functional integration if only a mockup was produced.
