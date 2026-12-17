# Contributing

Thank you for your help. This page explains how the module works, the rules it follows, and where to make the most common changes.

## Report a problem

False positives are the most useful reports. Please give:

- your PrestaShop and PHP versions, and the target level;
- the exact text of the finding;
- the code concerned, if you can share it: the first line of the method is often enough.

Remove customer names, credentials and domain names first.

## Run it locally

1. Put or symlink the module in `modules/glmigrationcheck` of a PrestaShop 1.7 test shop.
2. Install it from the module manager, then click **Configure**.

There is nothing to build: no Composer, no npm.

## How it works

The module always compares the shop with a reference. There are two kinds:

| Check | Compared with | Question |
|---|---|---|
| Database, core files | the **current** version of the shop | Is the shop still in its original state? |
| Overrides, third-party modules | the **target** version | Will this code still work after the update? |

This is why `data/schema/` and `data/core-files.txt` cover every version (each shop has its own), while `data/core-*.php` only holds the last version of each major (every shop goes to the same one).

```
glmigrationcheck.php   getContent(): reads the chosen level
        │
GlMigrationScanner     run(): calls each check…() method
        │              each problem goes through add()
        │
report.tpl             displays the findings
```

### Classes

| Class | Role |
|---|---|
| `GlMigrationScanner` | Runs the checks, decides how serious each problem is, writes the findings |
| `GlMigrationKnowledgeBase` | Target versions, PHP ranges, removed hooks, removed APIs listed by hand |
| `GlMigrationRemovedApis` | Finds the removed classes, static methods and inherited methods by comparing the `data/core-*.php` files |
| `GlMigrationSchema` | Compares the structure of the database |
| `GlMigrationCoreFiles` | Compares the core files with `data/core-files.txt`, made from the MD5 lists published by PrestaShop |
| `GlMigrationSourceFile` | Reads a PHP file from its tokens, without running it |
| `GlMigrationCoreClasses` | Looks up a class or a method in `data/core-*.php`, parents included |
| `GlMigrationSignature` | Compares two method signatures with the inheritance rules of PHP |

The comparison classes say **what is different**. Only the scanner decides **how serious it is**.

For an override, they work in this order:

```
GlMigrationSourceFile    "validateOrder() has 9 parameters"
GlMigrationCoreClasses   "PrestaShop 8 expects 10"
GlMigrationSignature     "$order_reference is missing"
GlMigrationScanner       blocking finding
```

To discover the code, start with `GlMigrationScanner::run()`, then `checkCoreFiles()`, the simplest check. `GlMigrationSourceFile` is the most technical part.

## Rules

- **Read-only.** No hook, no override, no table, no write on the shop.
- **PHP 5.6 syntax.** No scalar types, no `??`, `array()` instead of `[]`. The module must install on old 1.7 shops.
- **Never load a third-party module.** Its files are read as text: a broken module would crash the page.
- **Blocking means proven.** If you are not sure, the finding is "to check". A false alarm costs more trust than a cautious warning.
- **Say what was not checked.** When a check cannot run, add a finding. "No problem found" must stay true.
- **Never go online.** The diagnostic downloads nothing and sends nothing: ship the data in `data/`.
- Comments in English. CSS uses BEM, with the `glmc` prefix.

### Choices that may surprise you

- To 1.7.8.11, shops stay on PHP 7: different parameters are "to check", not blocking.
- A manual override that is compatible has its own group, because an override should belong to a module: PrestaShop then installs and removes it with the module. Exception: in `override/modules/x/`, a module can only install the override of the main file `x.php`.
- `vendor/`, `tests/` and `backward_compatibility/` folders are ignored in modules.
- The progress since the last run is kept in the browser (`localStorage`), not in the database.

## Common changes

### Add a removed API

Removed classes, static methods and methods inherited from the core (`$this->`) are found automatically, by comparing `data/core-*.php`. The rest must be listed by hand in `GlMigrationKnowledgeBase::removedSymbols()`, with the version that removed it:

```php
'->myMethod(' => '9.0', // call on an object: its class is unknown
'_MY_CONSTANT_' => '9.0',
```

If other classes have a method of this name, add it to `ambiguousSymbols()` too.

Check the removal in the PrestaShop source code, not only in the documentation, and give the link in your pull request.

### Add or change a text

1. Write the English text in the code, inside `l()`.
2. Add its translation to `dev/texts-fr.php`.
3. Run `php dev/build-translations.php`. It fails if a text is missing or no longer used.

The classic `l()` format is used because PrestaShop 1.7.6 does not read the `.xlf` files shipped by a module.

### Support a new PrestaShop version

1. Run `php dev/build-core-classes.php <PrestaShop folder> <version>`.
2. Change the version in `GlMigrationKnowledgeBase::route()`.
3. Add the database structure with `php dev/build-schemas.php <folder>`. It expects one `<version>.tsv` file per version (table, column, type), and **rebuilds the whole list**: give it every version, not only the new one.
4. Then run `php dev/build-core-files.php <folder>`. It reads the versions of `data/schema/versions.php`, and downloads their MD5 lists into this folder, which must be outside the module.

Never edit `data/` or `translations/fr.php` by hand: they are generated.

### Build the zip

Run `php dev/build-zip.php`. It writes `dist/glmigrationcheck.zip`, without `dev/`. Do not share the "Download ZIP" of GitHub: its folder does not have the name PrestaShop expects. If the module needs a new top-level file or folder, add it to the list in the script. Keep the zip under 2 MB, the default upload limit of PHP.

## Before a pull request

Open an issue before any large change, so that we can agree on it first. This module is maintained in my spare time: an answer can take a few weeks, and I may decline a pull request to keep the module simple.

GitHub runs the syntax check, the tests and the translation check on each pull request. I review it once they pass.

- Run `php dev/tests/check.php`: it must end with "All checks passed".
- Run the diagnostic on a 1.7 shop, for each level.
- Check that a clean shop still shows no difference in the database and the core files.
- For a fix, give a short code sample that was wrongly reported, or missed, before your change.
- Keep one subject per pull request.
- Your contribution is published under the licence of the module, OSL-3.0.

The tests need neither Docker nor PrestaShop, only PHP on your computer. `dev/tests/check.php` runs the scanner on the sample modules of `dev/tests/modules/`, then starts `check-edge-cases.php`, which covers cases that once gave a wrong report. Add yours there.

## Known limits

Help is welcome on the "To do" lines.

| Limit | Status |
|---|---|
| On PrestaShop 8, only tested on a fresh shop without third-party modules or overrides | To do |
| Overrides in `override/modules/` are not compared with the module they extend | To do |
| A module class whose core parent disappeared before 1.7.8.11 can be missed on older 1.7 shops | To do |
| Files added to the core folders are not reported | To do |
| Report export (PDF or HTML) | To do |
| Removed methods called on an object other than `$this` are only found when listed by hand | Open to discussion |
| Only the direct children of a core class are compared | Open to discussion |
| Templates of custom themes are not analysed | Open to discussion |
| Tables created by Doctrine, indexes and default values are not compared | Open to discussion |
| PrestaShop 1.6 | Needs a separate command line script |
| Newer versions of modules are not looked up | By choice: it would send the list of modules to a third party |
| Problems that only appear when the code runs | Out of scope: test on a copy of the shop |
