[Plexus](../README.md) › [Docs](README.md) › Why Plexus

# Why Plexus

This page is for a Laravel developer deciding whether Plexus is worth adding. It says why we built it, how it sits beside tools you may already have, and when you are better off without it.

## Why we built it

We built Plexus for our own Laravel site, to add an assistant and the collecting of news from RSS feeds to it without first building a separate AI stack. Both run on Plexus in production today.

Plexus is young (version 0.x). The [README](../README.md#what-it-does-not-do-yet) lists what it does not do yet.

## What Plexus is

The official `laravel/ai` SDK makes a call to a model an ordinary Laravel call. Plexus is built on it and adds what a feature needs around those calls:

- a flow you draw and change on a dashboard, its graph kept as versions in your database;
- a test of a version on your own examples, which Plexus calls an evaluation, before a version that calls a model can be switched on;
- limits on how many runs one caller or one conversation may start and what the flow may spend, checked before a run starts;
- a record of each run that starts, step by step, with what the model was given, what it answered and what it cost.

All of it lives in your application: its tables in your database, its queued runs on your queue, its dashboard behind your gates.

## Beside what you may already have

### An agent library

An agent library gives you an agent as a PHP class: its instructions, tools, history and structured answers, and in the mature ones streaming and a fallback to another provider. For one agent that chats with your users, it, or `laravel/ai` alone, is the simpler choice.

In Plexus an agent is one step of a flow. The flow brings the steps around it, the test before a version goes live, the limits and the record of each run. You change the flow and its limits on the dashboard instead of in code.

### A service that records model calls

Such a service records calls, keeps versions of a prompt, and can run experiments on datasets. The deep analysis of your traffic is its work.

Plexus runs the flow. A version holds the flow's whole graph and its documents, not one prompt, and the test is part of switching a version on. The two can sit side by side. An export of runs to such services is on the [roadmap](../ROADMAP.md).

### A visual workflow service

Such a service has a canvas, many ready integrations, and a server, users and database of its own.

The Plexus canvas lives inside your application, on your database, your queue and your gates. It has far fewer ready pieces: it ships one tool, which reads a feed, and other tools are your application's own code.

### Your own code on `laravel/ai`

For one flow, your own code is reasonable. As flows add up, the same pieces get written again: a check before release that lives in CI, where a deploy can go around it; a deploy for each change of a prompt; limits, records and screens in each project.

Plexus is those pieces put together once, with the check before a version goes live built into the package.

## When you do not need it

If one agent that rarely changes is all you need, `laravel/ai` alone is less to learn. If you have already put the pieces above together and they work, keep them.

If you need something Plexus does not do yet, say so in an [issue](https://github.com/neuromomentum-ai/plexus/issues): the order of the work can change with what people ask for.

[← Docs](README.md) | [Getting started →](getting-started.md)
