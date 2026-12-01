---
title: 'SDK: Quickstart'
nav_title: Quickstart
description: From an empty machine to a running SALLT app with the sample Todos domain, its admin panel, and its API.
section: packages
package: sdk
order: 15
tags: [sdk, quickstart, onboard]
status: ready
---

This page takes you from an empty machine to a running SALLT app: the sample Todos domain, a public page, an admin panel, and the Streams API. Every command was run in order on a fresh Ubuntu machine. Expect about 15 minutes.

## Requirements

You need PHP 8.2+ with Composer, and Node with npm. Install them with the tools Laravel documents instead of installing pieces by hand:

- [php.new](https://laravel.com/docs/installation#installing-php) installs PHP, Composer, and the Laravel installer with one command on macOS, Linux, or Windows. [Laravel Herd](https://herd.laravel.com) does the same with a graphical app on macOS and Windows.
- [Node and npm](https://nodejs.org/en/download) build the frontend assets. Herd already includes them.

Open a new terminal after installing, so `php`, `composer`, and `npm` are on your `PATH`.

If you install PHP another way, it needs the `dom`, `xml`, and `pdo_sqlite` extensions. Without `pdo_sqlite` the first migration fails quietly, and Composer still reports success.

## Create the app

The starter has no tagged release yet, so ask Composer for the development version:

```bash
composer create-project ryanthompson/sallt my-app --stability=dev \
  --repository='{"type":"vcs","url":"https://github.com/RyanThompson/SALLT"}'
```

Composer creates `.env` and the SQLite database, runs the first migration, and starts `streams:onboard`. Onboard asks a few questions about your app (frontend, panels, API, a sample Todos domain). Press Enter to accept each default: the kitchen-sink step below replaces these answers.

When it finishes, onboard prints a `Next:` hint. Skip it: the steps below run the same command with the options this guide needs.

Then move into the new folder. Run every command on this page from there:

```bash
cd my-app
```

## Install the Streams packages

The starter installs Core and the SDK. The admin panel needs Streams UI, and the sample page reads its data through the Streams API:

```bash
composer update streams/sdk
composer require streams/ui:1.0.x-dev streams/api:1.0.x-dev
```

`composer update streams/sdk` brings the SDK to the latest `1.0`. The starter's lock file still pins an older commit, which generates broken panel pages.

## Generate the app

Apply the kitchen-sink recipe. It turns on every option, including the API that the sample page and the panel provider need. `--apply` writes the Todos domain (model, repository, `streams/todos.json`), the public page, the panel, and an admin login. `--force` lets it rewrite the files the first onboard run already created.

`migrate` is a safety net: if your PHP has no `pdo_sqlite`, the first migration during create-project fails without an error, and this run shows it. Otherwise it prints `Nothing to migrate`.

```bash
php artisan streams:onboard --kitchen-sink --apply --force
php artisan migrate
php artisan streams:validate
```

`streams:validate` should report `0 invalid`.

## Build the frontend

Every page loads the app's Vite bundle, so build it before you open the app:

```bash
npm install
npm run build
```

Without this step every page returns HTTP 500 with `Vite manifest not found`. During development, `npm run dev` serves the assets instead.

## Run it

```bash
php artisan serve
```

Open:

- `http://127.0.0.1:8000`: the public Todos page.
- `http://127.0.0.1:8000/api/streams/todos/entries`: the API, returns JSON.
- `http://127.0.0.1:8000/admin`: redirects to the admin login.

Onboard seeds a development login in `.env.state`: email `admin@todos.test`, password `Password123123`. Change it before the app leaves your machine.

## Known issues

These are reported in [laravel-streams/streams-sdk#2](https://github.com/laravel-streams/streams-sdk/issues/2) and not fixed yet on `1.0`:

- **The admin login does not sign in.** The login layout stops Livewire from starting, so **Sign in** does nothing, and the login page is not registered with Livewire, so a submit returns 419. Until this is fixed, the quickstart ends at the login page.
- **The default recipe has no panel.** Without `--kitchen-sink` (API off), onboard never writes `StreamsServiceProvider`, so `/admin` returns 404. Use the kitchen-sink recipe above.
- **Panel pages are unstyled**, and **Add Todo returns HTTP 500** (`Call to undefined method ...::fields()`). Both are behind the login.
