xepress is free and open source. It runs anywhere PHP 8.2 runs: your laptop, a small server, a Raspberry Pi.

## On your computer

You need PHP 8.2 or newer with SQLite, and Composer.

```bash
gh repo clone acidtumbleweed/xepress
cd xepress
composer install
composer serve
```

Open **http://localhost:8000** and fill in the installer. [Installing xepress on your computer](article:installing-xepress-locally) explains each step and what to do when something goes wrong.

## On a server

Apache with PHP, four writable folders and a few minutes. [Installing xepress on a server](article:installing-xepress-on-a-server) walks through it from a fresh Ubuntu or Debian machine, including permissions, upload limits and HTTPS.

## Start with this guide

The installer's **Start with** lists the content packs that ship with xepress. Choose **The xepress guide** to get this whole site, with its articles, chapters, pages and menu, on your own machine.

Already have a site? Add just the guide, without touching your settings, theme, menu or pages:

```bash
php bin/xepress content import xepress-guide --category=xepress --no-site --no-theme --no-menu --no-pages
```

## The source

- **xepress**: [github.com/acidtumbleweed/xepress](https://github.com/acidtumbleweed/xepress)
- **phpxe**, the template compiler: [github.com/acidtumbleweed/phpxe](https://github.com/acidtumbleweed/phpxe)

The repository's README has a map of the code, and its `docs/` folder holds the references for plugins and content files. Themes are documented in `themes/default/README.md`.
