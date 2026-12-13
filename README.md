# Digital Work Permit System (HSE)

A web application for managing vendor work permit requests in the Health, Safety, and Environment (HSE) Division of PT XYZ (censored for privacy reasons). Built as part of an internship project. It replaces printed forms and wet signatures with a traceable digital approval flow.

## Features

- Permit submission by requesting departments (GA, MTC, PE, IT), with supporting document upload (JSEA).
- Multi-step approval flow: HSE review, JSEA approval, permit drafting, GM approval, issuance, execution, and completion.
- Role-based access: `admin`, `pemohon` (requester), `foreman_hse`, `spv_hse`, `ka_dept_ga`, `gm`.
- All status changes go through a single service class (`PermitWorkflow`) that enforces role and status guards.
- Request history (timeline) and approval records that capture the approver's name, role, and time.
- A revision expires earlier approvals and restarts the request from HSE review.
- Automatic permit numbers in the format `{n}/IK/UM/KRM/{roman month}/{year}`.
- Rule-based risk score (fixed weight per hazardous work type), not a predictive model.
- Permit letter as PDF and email notifications on each status change.

## Tech Stack

Laravel, Filament 3 (Livewire), dompdf, MySQL (production) or SQLite (local and tests), PHPUnit. Documents are kept in private storage.

## Running Locally

Prerequisites: PHP, Composer, Node.js, and the PHP extensions Laravel requires.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm run build
php artisan serve
```

Configure the database and mail settings in `.env`. Create initial accounts with a seeder or `php artisan tinker`. Never commit credentials to the repository.

After pulling changes that include new migrations, run `php artisan migrate` again.

## Testing

```bash
php artisan test
```

The automated tests cover the workflow service layer (`tests/Feature/PermitWorkflowTest.php`) and use in-memory SQLite and a fake mailer. The Filament UI is not covered by automated tests and is tested manually.

## Key Structure

| Location                          | Contents                                       |
| --------------------------------- | ---------------------------------------------- |
| `app/Services/PermitWorkflow.php` | Rules and transitions for permit status        |
| `app/Services/PermitNotifier.php` | Email notifications                            |
| `app/Models/`                     | Permit, document, approval, and history models |
| `app/Filament/`                   | Panel, resources, and pages (UI)               |
| `database/migrations/`            | Database schema                                |
| `tests/Feature/`                  | Automated tests                                |

## Notes

- The electronic signature is an approval button, not a certified electronic signature.
- The risk-score weights are assumptions that HSE has not yet validated.
- Company data and documents are internal and are not included in this repository.
