phpxe needs **PHP 8.2 or newer** and **Composer**.

## In a project

phpxe isn't on Packagist yet, so add its repository to your project's `composer.json`:

```json
{
    "repositories": [{ "type": "vcs", "url": "https://github.com/acidtumbleweed/phpxe" }],
    "require": { "acidtumbleweed/phpxe": "dev-main" },
    "minimum-stability": "dev",
    "prefer-stable": true
}
```

```bash
composer install
vendor/bin/phpxe build pages build
```

The repository is private for now: Composer asks for a GitHub token with read access to it the first time.

[Installing phpxe](article:installing-phpxe) has the details, including how to keep the compiler off your production server.

## The Bulma components

```bash
composer require --dev acidtumbleweed/phpxe-bulma
```

See [The Bulma components](article:phpxe-bulma-components).

## Try the examples

```bash
git clone https://github.com/acidtumbleweed/phpxe
cd phpxe/examples/blog
composer install
composer build
composer serve
```

Open http://localhost:8000, then read [The example blog](article:phpxe-the-example-blog).
