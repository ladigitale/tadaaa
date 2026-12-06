# Tadaaa API

Symfony 8 + API Platform 4 (FrankenPHP).

- Phase 0: scaffold + health check
- Phase 1: JWT auth + datasets
- Phase 2: offline sync
- Phase 3: MCP HTTP (`/mcp`) + PAT (`/api/access-tokens`)
- Phase 4: OAuth 2.1 AS for Claude.ai connectors (`/oauth/*`, `/.well-known/*`)
- Phase 5: dataset sharing (invites, members, reader/writer) + Mercure realtime
- Phase 6: link detectors (REST + MCP tools) + due-date fields on todos
- Salons d'artefacts (`/api/public/artifacts/{slug}/rooms`) : annuaire, entrée ouverte / code / sur demande, invités sans compte ; les données circulent sur Mercure (voir `.ops/deploy.md`)

## Local

Front only (no Docker), from the monorepo root: `yarn start`.

API via Compose:

```bash
docker compose up --build -d
```

- https://localhost:8443/api
- https://localhost:8443/api/health

`DATABASE_URL` points at the Compose `database` service.  
For PHP outside Docker, override in `.env.local`:

```bash
# Published Postgres port from compose.override.yaml (default 5433)
DATABASE_URL="postgresql://app:!ChangeMe!@127.0.0.1:5433/tada?serverVersion=16&charset=utf8"
```

## Tests

```bash
bin/phpunit tests/Functional tests/Service/ArtifactStatsServiceTest.php
```

Les tests fonctionnels (`tests/Functional`) utilisent la base `<DATABASE_URL>_test`, migrée au préalable :
`bin/console doctrine:migrations:migrate --env=test` ; sans elle, ils sont ignorés.
