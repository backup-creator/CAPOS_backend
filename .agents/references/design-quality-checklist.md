# Release checklist
- [ ] Role and device layouts match requested task; original branding and licensed assets.
- [ ] Tenant theme preview and contrast validated; business profile enables relevant features only.
- [ ] Cashier can add/edit/hold order, calculate cash change and recover from payment failure.
- [ ] Kiosk guest flow, required modifiers, optional upsell skip, timeout warning and privacy reset work.
- [ ] QR table context verified; order and payment states independent; kitchen transitions authorized.
- [ ] Public queue contains no personal data; reconnect and stale states visible.
- [ ] Loyalty earn/redeem/refund atomic, idempotent and tenant scoped.
- [ ] Empty, loading, sold-out, permission, network and concurrent update states tested.
- [ ] Keyboard, focus, screen reader, contrast, zoom and touch targets checked.
- [ ] Responsive viewport matrix checked; no clipped checkout or hidden actions.
- [ ] Build and feature tests run; no secrets, cross-tenant leaks or unverified payment claims.
- [ ] Tax, discount, receipt and privacy requirements verified with business before production; no blanket compliance claim.

Deliver design output as screen inventory, flow, annotated wireframes, tokens, component/state specs and acceptance tests. Deliver code output as integrated changes with file paths, setup instructions, tests and known gaps. For both, connect each design decision to implementation and verification. Prioritize blocking issues over cosmetic refinements.
