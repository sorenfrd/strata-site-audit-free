# Strata Site Audit (Free Edition)

Static-analysis, link, redirect, and configuration auditing plugin for WordPress and Elementor ([stratasiteaudit.com](https://stratasiteaudit.com)).

This repository contains the public WordPress.org **Free Edition** source code (v1.4.0, GPL-2.0-or-later).

## Architecture Highlights

- **PHP & CSS AST Static Analysis:** Parses active themes, snippet plugins, and page-builder metadata via 
ikic/php-parser and PHP-CSS-Parser to surface duplicate function definitions, hook collisions, double-loaded tracking tags/libraries, and conflicting CSS declarations.
- **Site-Wide Link & Redirect Graph Auditing:** Traces broken internal links to exact pages and widgets and flags redirect chains, loops, 404 targets, and cross-plugin conflicts across Redirection, Rank Math, Yoast, and Safe Redirect Manager.
- **Safety-First Remediation:** Snapshot-backed undoable fixers (never mutates theme files or deletes permanently), SSRF-hardened external link checking, and chunked background scans built for shared hosting.
- **Modern WordPress Engineering:** PHP 7.4 to 8.4, WordPress REST API, React admin interface with zero build step (htm), and strict coding/static-analysis standards (PHPUnit, PHPStan, PHPCS).

## Links

- **Product & Pro Edition:** https://stratasiteaudit.com
- **Author:** Soren Ford ([sorenford.com](https://sorenford.com) | [LinkedIn](https://linkedin.com/in/soren-w-ford))

