## [0.1.0] - 2026-11-29

- App Store and Play purchases made through RevenueCat grant the owner's plan. Webhooks trigger a sync that reads the REST API v2, and access follows RevenueCat's `gives_access` flag.
- Each owner gets a random RevenueCat app user id.
- Webhooks are authenticated by the Authorization header, RevenueCat's HMAC signature, or both, and each event is processed once.
- `revenuecat:sync` refreshes one customer or every open subscription.
