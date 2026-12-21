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

Generate a local SALLT app with the sample Todos domain, then check its public page, API and admin panel. This walkthrough was tested on a fresh Ubuntu machine with PHP 8.5, Composer 2 and Node.js 24.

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

Run the remaining commands from the new app directory:

```bash
cd my-app
```

## Generate the app

The starter installs Streams Core and the SDK. When you apply the `--kitchen-sink` recipe, the SDK installs Streams UI and Streams API through Composer and generates the Todos domain, public page, admin panel and login.

> Use `--force` only in the fresh app you just created. It can overwrite existing scaffold files.

`migrate` is a safety net: if your PHP has no `pdo_sqlite`, the first migration during create-project fails without an error, and this run shows it. Otherwise it prints `Nothing to migrate`.

```bash
php artisan streams:onboard --kitchen-sink --apply --force
php artisan migrate
php artisan streams:validate
```

For this recipe, `streams:validate` should report `3 checked, 0 invalid.` This checks the stream definitions. You'll check the running app below.

## Build the frontend

Build the Vite assets before opening the app:

```bash
npm install
npm run build
```

If you see `Vite manifest not found`, check that the build finished successfully. During development, `npm run dev` serves the assets instead.

## Run it

```bash
php artisan serve
```

Use the URL printed by Artisan (usually `http://127.0.0.1:8000`) to check these paths:

- `/` shows a placeholder page titled **Todos**.
- `/api/streams/todos/entries` returns JSON. An empty example can return `data: null`.
- `/admin` redirects you to the login page if you're signed out. Sign in to open **Manage Todos** at `/admin/todos`.

Onboard seeds a development login in `.env.state`: email `admin@todos.test`, password `Password123123`. Change it before the app leaves your machine.

## What to expect in the panel

On **Manage Todos**, choose **Add Todo**. The generated form opens with a text field for the title. This is as far as the example goes: there is no save button, and pressing Enter reloads the page without adding a Todo.

The panel may appear unstyled even after a successful Vite build. See [the onboarding discussion](https://github.com/laravel-streams/streams-sdk/issues/2) for background.
