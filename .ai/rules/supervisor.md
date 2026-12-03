---
paths:
  - '{docker-compose.production.yml,tests/Feature/SupervisorShutdownOrderTest.php,docker/supervisor/**}'
---

# Supervisor

## Supervisord stops one program at a time, not one priority at a time
When the container stops, supervisord stops the programs of `docker/supervisor/supervisord.conf` from the highest `priority` down, but each `[program:x]` is its own group: programs that share a priority stop one after another, each within its own `stopwaitsecs`. The order is set by hand (queue workers, scheduler and inertia-ssr at 900, nginx 30, php-fpm 20, redis and memcached 10) and pinned by `tests/Feature/SupervisorShutdownOrderTest.php`. With every worker mid-way through a long job the stop takes the sum of their `stopwaitsecs`, well over `stop_grace_period: 150s` in `docker-compose.production.yml`, and Docker kills the container first. Stopping the workers in parallel needs a `[group:...]`; changing a priority does not do it.
