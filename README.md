# Enrolment Sync: starter

Replace this file with your own README (see the challenge brief for what it must contain).

Provided:

- `docker-compose.yml`: PostgreSQL 16, a PHP 8.4 service and a Node 22 service. Extend it.
- `sample/enrolments_sample.csv`: a small example export. Real files are larger and messier.
- `docs/CONVENTIONS.md`: coding conventions for this project.

enrolment-sync/
├── bin/
│   └── sync
├── config/
│   └── database.php
├── database/
│   └── schema.sql
├── public/
│   └── index.php
├── src/
│   └── Infrastructure/
│       └── Database/
│           └── ConnectionFactory.php
├── web/
│   ├── src/
│   │   ├── api-client.ts
│   │   ├── App.tsx
│   │   └── main.tsx
│   ├── index.html
│   ├── package.json
│   ├── tsconfig.json
│   └── vite.config.ts
├── .dockerignore
├── .env.example
├── .gitignore
├── composer.json
├── Dockerfile
└── docker-compose.yml

Remove-Item .\smoke-csv.php