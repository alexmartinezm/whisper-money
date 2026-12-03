---
paths:
  - app/Http/Middleware/HandleInertiaRequests.php
---

# Middleware

## features.fullImportSettings: on Settings pages for everyone, on every page only with the Forecast flag
`features.fullImportSettings` is shared on Settings pages for everyone and on every page only with the Forecast flag (the user menu lists the Settings pages); never on every page for everyone, which would cost each user a query per page once the import window is closed. Its value stays `User::canSeeFullImportSettings()`: the `FULL_IMPORT_ENABLED` window, or an import that can still be undone. The flags the props share (`Forecast` included) are read in the one `Feature::for($user)->values([...])` call of `resolveFeatureFlags()`: a new flag joins that list rather than adding a lookup; `ForecastFlagOffTest` counts one read of the flags per page.
