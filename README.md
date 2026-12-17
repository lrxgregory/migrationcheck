# Migration check for PrestaShop 8 and 9

[Version française](README_FR.md)

A PrestaShop module that tells you **what will break before you update your shop**: overrides, third-party modules, modified core files, database and PHP version.

It runs from the back office, on click, and **changes nothing on your shop**.

## What you get

The module shows the levels left for your shop: last 1.7 (1.7.8.11), last 8 (8.2.9), last 9 (9.2.2). Choose one, and the report sorts what it finds:

| Group                              | Meaning                                     |
| ---------------------------------- | ------------------------------------------- |
| **Breaks the shop**                | Fix it before the migration                 |
| **Overrides to move to a module**  | They still work, but no module manages them |
| **To check on a copy of the shop** | May cause a problem, needs a test           |
| **Information**                    | Checks that found nothing, or could not run |

Each finding gives the reason and where to look.

## What it checks

- **PHP:** is your version supported by the target PrestaShop?
- **Overrides:** which module installed each one, which were added by hand, and which are incompatible with the target version.
- **Third-party modules:** removed functions, classes and hooks, classes incompatible with the target core, declared compatibility. For every module: updates that were started but not finished.
- **Core files:** files modified or missing, compared with the official list for your version.
- **Database:** core tables and columns missing, added or changed, compared with a fresh install of your version.
- **Theme:** warns you when the theme is not a default one.

## Installation

Requires PrestaShop 1.7.0 or later and PHP 5.6 or later.

1. Put the module in a folder named `glmigrationcheck`, and zip that folder.
2. In the back office, open **Modules > Module Manager > Upload a module** and choose the zip.
3. Click **Configure**, then choose a level.

Tested in the back office on PrestaShop 1.7.6.9 (PHP 5.6), 1.7.8.11 (PHP 7.4) and 8.2.9 (PHP 8.1). The interface is in English and French.

## Privacy

- **Read-only:** no hook, no override, no table added. Only the structure of the database tables and the list of modules, hooks and shop themes are read, never your customers, orders or products.
- **No connection to the outside:** the diagnostic downloads nothing and sends nothing. The official lists of core files are shipped with the module, and everything is compared on your server.
- **Nothing is sent to the author.** The "Contact support" button opens your mail app with a prefilled message (PrestaShop and PHP versions, number of points found): you decide whether to send it. The report ends with a link to book a call, which you are free to ignore.

## Limits

This report helps you prepare a migration, it does not replace a test on a copy of your shop.

- The code is read, not executed: some problems only show up when the shop runs.
- A compatible override can still behave differently, because the core code around it may have changed.
- The code of modules published by PrestaShop is not checked.
- Newer versions of your modules are not looked up: check them in the module manager and with each publisher.
- Templates of custom themes are not analysed, and changes made by hand in a default theme are not detected.
- Files added to the core folders are not reported.
- Core files and database are compared up to PrestaShop 9.2.2. For a version released later, the report says they were not checked: update the module.
- About fifteen database tables are not covered (languages, shops, back office menu, attributes, stock movements…).
- At most 400 PHP files are read per module, up to 500 KB each. The report tells you what was left out.

## Contributing

Bug reports and false positives are welcome: please give your PrestaShop version, the target level and the finding. To understand the code or propose a change, read [CONTRIBUTING.md](CONTRIBUTING.md).

## Licence

[OSL-3.0](LICENSE)

Created and maintained by [Grégory Leroux](https://gregoryleroux.com), freelance PrestaShop developer.
