Every page xepress shows, from the admin's article list to your theme's front page, is drawn by **phpxe**, a template compiler written alongside xepress. phpxe's idea is to do all the work of understanding a template **once, at build time**, so that each request does almost nothing. This article explains how it does that, what its template language looks like, and why the design matters for speed and for safety.

## Compile once, run many times

A template engine has to answer the same questions about every template: which parts are fixed markup, which are values, where the loops and conditions are, which tags are components and where those live. Most engines answer them on every request, or cache half-finished answers.

phpxe answers them at build time and writes the result down as an **assembly**: a flat list of instructions, such as *write this markup*, *print this value escaped*, *repeat these instructions for each item*, *run this component*. At run time, a tiny runtime walks straight through the list.

```
 your .html ──► Parser ──► nodes ──► Compiler ──► Assembly ──► build/*.php
                                                                    │
            each request: AssemblyLoader ──► Context (your values) ──► HTML
```

The assemblies are saved as PHP files, so PHP's opcode cache keeps them in shared memory, already loaded. phpxe's own benchmark draws a blog page with a layout and twenty components in about **83 microseconds**, close to hand-written PHP (52) and about twice as fast as the popular engines (Twig 168, Latte 192, Smarty 190, Blade 220).

phpxe comes as three libraries: a **parser**, a **compiler** and the **assembly** runtime. A site that doesn't need to compile on the server can deploy only the runtime. xepress ships the compiler too, because owners build themes from the browser.

## The language

Templates are ordinary HTML with a few additions.

### Values

```html
<h1>Hello, {name}!</h1>
<a href="/users/{user[id]}">{user[name]}</a>
<p>{subtitle?}</p>
```

`{name}` prints a value, `[...]` indexes into arrays (and objects), and `?` marks a value as optional: printed if present, nothing if not. Without the `?`, a missing value is an error. That's deliberate, because it catches typos instead of printing blanks.

**Every value is HTML-escaped.** Only values the program has marked as trusted HTML (in xepress, cleaned article bodies) are printed as they are. Braces count as a value only when they look like one, and never inside `<script>`, `<style>` or comments, so CSS and JavaScript can be written normally.

### Conditions

```html
<if cond="{user?}">Welcome back
<elseif cond="{visits}" gt="10" />Nice to see you again
<else />Hello</if>
```

Comparisons are `eq`, `gt`, `gte`, `lt` and `lte`, with `not` to reverse.

### Classes

```html
<a class="nav" class:active="{item[current]}" href="{item[url]}">{item[label]}</a>
```

`class:name` adds a class only when its value is true.

### Loops

```html
<foreach collection="{articles}" as="article">
    <h2>{article[title]}</h2>
<else />
    <p>Nothing yet.</p>
</foreach>
```

An `<else />` inside a loop is shown when the list is empty. Loops also know their position (first, last, a given index) and their keys.

## Components

A component is a template used as a tag. In xepress, a theme's `components/card.html` is `<theme-card>`, and a plugin's are named after the plugin:

```html
<theme-card title="{article[title]}" url="{article[url]}">
    <p>{article[excerpt]}</p>
</theme-card>
```

```html
<!-- components/card.html -->
<article class="card">
    <h2><a href="{url}">{title}</a></h2>
    <children />
</article>
```

- **Attributes are variables** inside the component, and keep their type (a list stays a list).
- **`<children />`** is where whatever was written between the component's tags goes.
- **Named slots** let a component take several pieces. A layout can have a `head` slot, a `hero` slot and the main content.
- **`{...rest}`** passes on attributes the component didn't name.

Components are resolved **at build time**. A component that doesn't exist is a build error, not a blank space on a live page.

## Errors at build time

The compiler reports problems with the **file and line**: an unclosed tag, an unknown component, a malformed condition. xepress adds a check of its own: a theme template that uses a setting its `theme.json` doesn't define fails to build. Because a theme is compiled into a fresh folder and swapped in only on success, these errors never reach visitors. The site keeps its last good build. See [Editing a theme in the browser](article:editing-a-theme-in-the-browser).

## Safe by construction

Two rules make phpxe a good fit for templates that people other than the site's developer write:

1. **No PHP.** A template containing `<?php` is refused. A template can only arrange values the program hands it.
2. **Escaping by default.** A template author can't forget to escape, because escaping isn't something they do.

Together, these mean an uploaded theme can make a site look bad, but it can't run code on the server or turn a visitor's comment into a script. That's what lets xepress offer theme editing in the browser, and themes as `.zip` files, without handing out the keys to the server. The [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe) adds password confirmation and logging on top.

## Plugins for the compiler

phpxe has plugins of its own: libraries of ready-made components installed with Composer. xepress's admin is built with **phpxe's Bulma plugin**, which provides `<bulma-button>`, `<bulma-field>`, `<bulma-title>` and the rest as components. That's why the admin's templates are short and consistent.

## Where to learn more

phpxe's README is a tutorial by example: every feature with a template, the values set, and the real output. Its `examples/` folder has a complete blog. In xepress, `themes/default/` is the best place to see phpxe in daily use, and the theme editor's **What templates can use** panel lists every value a theme receives.

Next: [The database: baselines and patches](article:the-database-schema).
