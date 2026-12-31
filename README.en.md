# FinOps for GLPI

[![License: GPLv3](https://img.shields.io/badge/license-GPLv3-blue)](LICENSE) [![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](composer.json) [![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-green)](setup.php) [![CI](https://img.shields.io/github/actions/workflow/status/parime/glpi-finops/ci.yml?branch=dev&label=CI)](https://github.com/parime/glpi-finops/actions/workflows/ci.yml) [![Version](https://img.shields.io/github/v/release/parime/glpi-finops?label=version)](https://github.com/parime/glpi-finops/releases/latest) [![Downloads](https://img.shields.io/github/downloads/parime/glpi-finops/total?label=downloads)](https://github.com/parime/glpi-finops/releases) [![PHPStan level 6](https://img.shields.io/badge/PHPStan-level%206-brightgreen)](phpstan.neon) [![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Coverage](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=coverage)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Security](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Reliability](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![Maintainability](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-finops&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-finops) [![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/parime/glpi-finops/badge)](https://scorecard.dev/viewer/?uri=github.com/parime/glpi-finops)

[🇫🇷 Français](README.md)

**See what your cloud and virtualisation really cost, per GLPI asset, entity and cost centre.**
Cloud bills usually live outside the asset inventory: nobody knows which server, application or
department a cost line belongs to. FinOps brings those costs into GLPI and ties them to the assets
they pay for.

## Overview

**All your providers in one place**

- **Imports** of AWS Cost and Usage Reports (CUR), Azure Cost Management exports, the Google
  Cloud billing export, FOCUS files and a generic CSV format: preview before writing, re-import without duplicates, import log.
- **Scheduled import**, off by default: the new files of a server folder, an S3 storage (Amazon and compatible)
  or an Azure Blob container, read only once and never changed.
- **Direct read-only connections**: AWS Cost Explorer (daily costs per account and service, paid
  calls kept within a limit), Azure Cost Management API (cost details of a subscription, one report
  per finished month, read-only service principal), Google Cloud (billing export read in
  BigQuery, volume estimated then limited), OVHcloud (invoices and Public Cloud usage),
  Scaleway (monthly consumption per project and product category),
  OUTSCALE (monthly consumption per resource),
  generative AI (OpenAI and Anthropic costs per project, model and API key) and Sangfor SCP (virtual
  machines costed from a price grid you set).
- **On-premises virtualization**: cost per machine and per day on Proxmox VE and VMware vSphere (read-only API)
  and Hyper-V (CSV file made by PowerShell), from your prices per platform, cluster or host.
- **Kubernetes**: the cost of a cluster per namespace and workload, read from OpenCost, with idle capacity
  shown apart. It splits the cost of the nodes already imported and never inflates a total.
- **Containerized services**: with the Docker Inventory plugin, the cost of each service from the cost of its
  host, and what it reserves above its measured usage, as an amount.
- **Carbon footprint** next to the costs (off by default): figures of AWS, Azure and Google Cloud imported, optional
  estimate labelled as such, share of the costs without data always shown.
- **Microsoft 365 licenses** bought, assigned and unused (Microsoft Graph, read only): estimated
  monthly saving and review ticket; no name stored, nothing added to the totals.
- **Provider dependency**: share of each provider in the spending, linked GLPI suppliers and, with GRC
  Manager, criticality, risks and cost of the business processes.
- **Application costs**: servers, containers, contracts and licenses of each GLPI application, with nothing
  counted twice; what has no known cost is shown as such.
- **GLPI contracts and licenses** next to the imported costs, spread over time: off by default, counted
  only on decision so that the same invoice is never added twice.
- **Costs by provider and by month**, one table per currency. With a reference currency and your
  monthly rates, a converted total is shown next to the original amounts; without them, two currencies
  are never added up.
- **Reservations and savings plans**: utilization, coverage and end dates read from the AWS, Azure and FOCUS
  exports, with the GLPI contract created in one click; data missing from the export is shown as such.

**Costs tied to your assets**

- **Assisted linking** of a resource (instance, VM, disk, database) to a GLPI computer, application
  or network device, with the rule that found it; "FinOps" tab on the asset.
- **Machines missing from GLPI**: the billed virtual machines GLPI does not know, to be created as computers
  after a preview, already linked to their costs.
- **Mandatory tags** (owner, cost centre, environment): compliance rate and resources without a
  known owner.

**Control and allocation** (Management > FinOps)

- **Unit costs**: cost per user, computer, solved ticket or business metric, month by month, with
  optional alerts.
- **Saved views**: filters and grouping kept, shared with a group, sent weekly or monthly by GLPI
  notification, each person with their own rights.
- **Support costs**: ticket costs and time by entity, technician or category, monthly time-spent
  statement per customer, valued, exportable and frozen once closed.
- **Budgets** per entity, provider, account, cost centre or tag: alert thresholds, end-of-period
  projection, notifications, proposed ticket when a budget is overrun.
- **Purchase orders** charged to the GLPI or FinOps budgets, once turned on: receipts, invoices, purchase
  request by ticket, committed and available amounts, never counting twice what is ordered then invoiced.
- **Estimate before deployment** on a ticket, a change or a project (with the total of its tickets and changes),
  once turned on: lines entered by hand, Infracost file, Azure public prices or on-premises price list, what is left
  on the budget, then comparison with the actual cost.
- **Cost anomalies** per provider and service, method explained on screen.
- **Forecasts and trends**: month-end projection, three-month forecast with a confidence range.
- **Virtual tags**: your own rules fill in or group the provider tags, with a preview, without changing
  anything at the provider or in the imported costs.
- **Showback and chargeback**: allocation per entity, cost centre or tag, chargeback rules with
  shared costs, **accounting export** and frozen closed months.
- **Under-used resources**: stopped but billed VMs, unattached disks, unused reserved IPs, low CPU,
  with a review ticket and, when turned on, an alert by notification.
- **GLPI dashboard cards**.

Roadmap: [repository issues](https://github.com/parime/glpi-finops/issues).

## Principles

- **Read-only** towards providers and hypervisors: the plugin reads, it never stops, deletes or
  changes anything on their side.
- **Nothing changes by itself in GLPI**: the plugin proposes, a human validates.
- **Entities respected**: each line belongs to the entity chosen at import; everyone only sees the
  entities of their session.
- **No outgoing call** without an explicit setting by an administrator; secrets encrypted.
- Settings in the plugin page only, a single menu entry (Management > FinOps).

The plugin follows the [common charter of the plugins](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md).

## Compatibility

- GLPI 11 and 12 (a single code base, see `src/Compat/`).
- PHP 8.2 to 8.5 (GLPI 12: 8.3 to 8.5).

## Installation

1. Download the archive of the latest version (*Releases* tab) and extract it into `plugins/`: the
   folder must be named `finops`.
2. Setup > Plugins: install then enable **FinOps**.
3. Profiles that can change the GLPI configuration get every right of the plugin; the others are set
   in Administration > Profiles > **FinOps** tab.

## Usage

- **Setup > Plugins > FinOps**: installed version and latest release on GitHub, default currency,
  largest file accepted, available cost sources.
- **Management > FinOps**: costs, forecasts, resources, budgets, anomalies, allocation, optimisation, import.

The step-by-step tutorial is assembled in `docs/TUTORIAL.md` at each release, from `docs/tutorial/`.

**Data backup**: before an uninstallation and before each update, the plugin saves its data in
`files/_plugins/finops/backups/` (if the backup fails, nothing is deleted or migrated; the provider
keys stay encrypted). Restore from the console, always simulated first:
`php bin/console plugins:finops:backup:restore <file> [--apply]`. Details, rollback after a failed
update and retention: tutorial step "Back up and restore the plugin data"
(`docs/tutorial/en/0110-backup-restore.md`).

## Documentation

- [Cost reading API](docs/cost-api.md) for the other plugins.
- [Accessibility statement](docs/ACCESSIBILITY.en.md): what is checked, and what is not.
- [CHANGELOG.md](CHANGELOG.md): changes by version.
- [CONTRIBUTING.md](CONTRIBUTING.md): contributing, and adding a feature without conflicts.
- [SECURITY.md](SECURITY.md): reporting a vulnerability.

## Reuse and citation

This plugin is licensed under **GPL-3.0-or-later**. Any copy or adaptation, even of a single file,
keeps the licence header of each file and the `NOTICE` file, stays under the GPL with its source
code, and states the changes. To cite the project, see `CITATION.cff`.

## License

GNU General Public License v3.0 or later: see [LICENSE](LICENSE).
