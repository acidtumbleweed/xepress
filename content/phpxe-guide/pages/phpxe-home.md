**phpxe** is a template compiler for PHP. Write pages and components as HTML with `{variables}`, `<if>`, `<foreach>` and tags of your own; phpxe turns them into plain PHP code before your site serves a single request.

- **Fast**: about twice as fast as Twig, Blade, Latte and Smarty, and close to hand-written PHP.
- **Safe**: every value is escaped, and templates can't contain PHP.
- **Components**: a component is an HTML file. Attributes, children, slots and pass-through attributes, with an optional PHP class.
- **Small in production**: deploy the runtime and the compiled pages; the compiler stays on your machine.

```html
<site-layout title="Home">
  <h1>Hello, {user[name]}!</h1>
  <foreach collection="{posts}" as="post">
    <post-card post="{post}" />
  </foreach>
</site-layout>
```

## Where to start

- New to phpxe? Read [What is phpxe?](article:what-is-phpxe), then [Your first phpxe page](article:your-first-phpxe-page).
- Looking something up? The [quick reference](article:phpxe-quick-reference) has everything on one page.
- Shipping a site? See [Deploying a phpxe site](article:phpxe-deploying-a-site).

## The guide

The guide is in eight parts, meant to be read in order but useful on their own:

1. [Getting started](category:phpxe-start): what phpxe is, installing it, a first page, how a project fits together.
2. [The template language](category:phpxe-language): values, escaping, conditions, loops, attributes.
3. [Components](category:phpxe-components): templates as tags, children and slots, scope, PHP classes.
4. [The compiler](category:phpxe-compiler): building, `phpxe.json`, output formats, custom elements and inputs, the parser.
5. [The runtime](category:phpxe-runtime): loading and rendering, values, errors, performance.
6. [Plugins](category:phpxe-plugins): using them, the Bulma components, writing your own.
7. [Sites in production](category:phpxe-production): deploying, the example blog, recipes, testing.
8. [Inside phpxe](category:phpxe-inside): how it works, where it came from, the quick reference.
