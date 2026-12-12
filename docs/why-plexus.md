[Plexus](../README.md) › [Docs](README.md) › Why Plexus

# Why Plexus

Read this page if you are deciding whether to add Plexus to a Laravel application.

## Why we built it

We built Plexus because we wanted an assistant on our own Laravel site, and a flow that collects news from RSS feeds, without first building a separate AI stack. Both run on Plexus in production today.

Plexus is young (version 0.x). The [README](../README.md#what-it-does-not-do-yet) lists what it does not do yet.

## What Plexus is

With the official `laravel/ai` SDK, calling a model is an ordinary Laravel call. Plexus is built on it and adds:

- a dashboard where you draw and change a flow, and versions of its graph kept in your database;
- a test on your own example questions, called an evaluation; a version that calls a model cannot be switched on until it passes;
- limits, checked before a run starts, on how many runs one caller or one conversation may start and on what the flow may spend;
- a record of each run that starts, step by step, with what the model was given, what it answered and what it cost.

All of this lives in your application. The tables are in your database, queued runs go on your queue, and your gates decide who opens the dashboard.

## Beside what you may already have

### An agent library

An agent library has you write an agent as a PHP class, with its instructions, tools, history and structured answers. The mature ones also stream, and can fall back to another provider. If all you need is one agent that chats with your users, one of these, or `laravel/ai` alone, is simpler.

In Plexus an agent is one step of a flow. The flow holds the steps around it, and the test before a version goes live, the limits and the run records belong to the flow too. You change the flow and its limits on the dashboard, with no change to your code.

### A service that records model calls

This kind of service records calls, keeps versions of a prompt and can run experiments on datasets. It is the place for a deep analysis of your traffic.

Plexus runs the flow itself. A version covers the flow's whole graph and its documents, and the test is part of switching a version on. You can use both. Exporting runs to such services is on the [roadmap](../ROADMAP.md).

### A visual workflow service

A workflow service has a canvas, many ready integrations, and a server, users and database of its own.

Plexus has a canvas too, as a page in your own application, and it uses your database, your queue and your gates. It has far fewer ready pieces. Plexus ships one tool, which reads a feed; other tools are your application's own code.

### Your own code on `laravel/ai`

For one flow, writing it yourself is reasonable. As flows add up you write the same pieces again: a check before release, limits, records and screens in each project. The check lives in CI, where a deploy can go around it, and each change to a prompt needs a deploy.

Plexus has these pieces already, and its check is built into the package.

## When you do not need it

If you have one agent that rarely changes, `laravel/ai` alone is less to learn. If you have already put these pieces together yourself and they work, keep them.

If you need something Plexus does not do yet, [open an issue](https://github.com/neuromomentum-ai/plexus/issues). The order of the work can change with what people ask for.

[← Docs](README.md) | [Getting started →](getting-started.md)
