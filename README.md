<div align="center">

![Extension icon](Resources/Public/Icons/Extension.svg)

# TYPO3 Recordlist

**Quickly create feature-rich TYPO3 backend modules for managing records**

</div>

[![TYPO3](https://img.shields.io/badge/TYPO3-13.4%20%7C%2014.0-orange.svg)](https://typo3.org/)
[![PHP](https://img.shields.io/badge/PHP-8.2+-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-green.svg)](LICENSE)

---

This extension provides a powerful abstract controller for creating advanced record listing backend modules in TYPO3. Save development time
by extending `AbstractBackendController` instead of building record lists from scratch.

![Screenshot](Documentation/Images/Preview.png)

## Table of Contents

- [Why Use This Extension?](#why-use-this-extension)
- [Features](#features)
- [Requirements](#requirements)
- [Install](#install)
- [Quick Start](#quick-start)
- [Customization](#customization)
    - [Templates](#templates)
    - [Custom Template Configurations](#custom-template-configurations)
    - [Modifying Records](#modifying-records)
    - [Custom Filters](#custom-filters)
        - [Default Filters](#default-filters)
        - [Filter Visibility Independent of Columns](#filter-visibility-independent-of-columns)
        - [Modify Query Builder Filters](#modify-query-builder-filters)
    - [Column Configuration](#column-configuration)
    - [Custom Actions](#custom-actions)
- [Documentation](#documentation)
- [Contributing](#contributing)

## Why Use This Extension?

Building custom backend modules for listing and managing records typically requires significant boilerplate code. This extension eliminates
that overhead by providing:

- **Rapid Development**: Get a fully-functional backend module with just a few lines of code
- **Rich Features Out-of-the-Box**: Filtering, sorting, pagination, inline editing, and more
- **Multiple Table Support**: Manage related tables in a single module with automatic table switching
- **Workspace Integration**: Built-in support for TYPO3 workspaces with simplified approval workflows
- **Highly Customizable**: Override templates, modify queries, add custom columns, and extend behavior

## Features

- **List records** from any TYPO3 table
- **Filter records** by any field with customizable filters
- **Sort records** by any column
- **Configurable columns** with user-customizable visibility and order
- **Inline editing** for quick record updates
- **Multiple tables** in a single module with dropdown selection
- **Multiple templates** with per-template action control
- **Workspace integration** for content approval workflows
- **Pagination** for handling large datasets
- **View record** button linking to frontend preview
- **Row selection** with checkbox, row click, and keyboard shortcuts (Shift+Click, Ctrl/Alt+Click)
- **Batch field editing** from column headers for selected or all records

## Requirements

- TYPO3 13.4+ or 14.0+
- PHP 8.2+

## Install

```bash
composer require xima/xima-typo3-recordlist
```

## Quick Start

Get a working backend module in 3 simple steps:

### 1. Extend new controller from `AbstractBackendController`

The controller must implement `getTableNames()` (which tables to manage) and `getRecordSources()`
(which pages/folders to collect records from):

```php
<?php
// EXT:my_extension/Classes/Controller/UserController.php

namespace Vendor\MyExtension\Controller\Backend;

use Xima\XimaTypo3Recordlist\Controller\AbstractBackendController;
use Xima\XimaTypo3Recordlist\Dto\RecordSource;

class UserController extends AbstractBackendController
{
    public function getTableNames(): array
    {
        return ['fe_users'];
    }

    protected function getRecordSources(): array
    {
        return [new RecordSource(pid: 7, includeSubpages: true, depth: 1)];
    }
}
```

> See [Record Sources](#record-sources-multiple-directories--sites) for advanced page collection options, including multiple folders and cross-site support.

**Note:** For multiple tables in one module, return multiple table names:

```php
public function getTableNames(): array
{
    return ['be_users', 'be_groups', 'sys_filemounts'];
}
```

### 2. Register Backend Module

Register your module using
the [Backend module API](https://docs.typo3.org/m/typo3/reference-coreapi/12.4/en-us/ExtensionArchitecture/HowTo/BackendModule/ModuleConfiguration.html).
The key setting is `controllerActions`, which must reference your controller:

```php
<?php
// EXT:my_extension/Configuration/Backend/Modules.php

use Vendor\MyExtension\Controller\Backend\UserController;

return [
    'my_extension_users' => [
        'parent' => 'web',
        'position' => ['after' => 'list'],
        'access' => 'user',
        'iconIdentifier' => 'content-text',
        'workspaces' => '*',
        'labels' => 'LLL:EXT:my_extension/Resources/Private/Language/locallang_module.xlf',
        'extensionName' => 'MyExtension',
        'controllerActions' => [
            UserController::class => [
                'processRequest', // Required action
            ],
        ],
        'inheritNavigationComponentFromMainModule' => false,
    ],
];
```

### 3. Configure Template Path

Add the template path to your
sitepackage [using TSconfig](https://docs.typo3.org/c/typo3/cms-core/main/en-us/Changelog/12.0/Feature-96812-OverrideBackendTemplatesWithTSconfig.html#feature-96812):

```typoscript
# EXT:my_extension/Configuration/page.tsconfig
templates.vendor/my-extension.1740563365 = xima/xima-typo3-recordlist:Resources/Private/
```

**That's it!** Your backend module is now ready to use. Open the TYPO3 backend and navigate to your new module to see it in action.

> 💡 **Tip:** Check out the [Example directory](Classes/Controller/Example) for working implementations including single-table and
> multi-table modules.

## Customization

The extension is highly customizable through method overrides in your controller. Here are the most common customization options:

### Templates

Override templates, partials, or sections by configuring an additional template path in your TSconfig:

```typoscript
# EXT:my_extension/Configuration/page.tsconfig
templates.vendor/my-extension.1740570140 = my-vendor/my-extension:Resources/Private/TemplateOverrides
```

Inside your TemplateOverrides folder, create a `Templates` directory, copy the [Default.html](Resources/Private/Templates/Default.html)
file, and customize it.

### Custom Template Configurations

By default, there is only one template (`Default`) available. If you define multiple templates, the template selection appears automatically
in the View dropdown and the selection is persisted. To define which templates are available, override `getTemplateConfigurations()`:

```php
class NewsController extends AbstractBackendController
{
    protected function getTemplateConfigurations(): array
    {
        return [
            'Default' => [
                'title' => 'LLL:EXT:my_extension/Resources/Private/Language/locallang.xlf:template.list',
                'icon' => 'actions-list',
            ],
            'Cards' => [
                'title' => 'LLL:EXT:my_extension/Resources/Private/Language/locallang.xlf:template.cards',
                'icon' => 'actions-menu',
                'actions' => ['templateSelection', 'newRecord'], // Only show template switcher and new record button
            ],
        ];
    }
}
```

Create corresponding template files (e.g., `Default.html`, `Cards.html`) in your `Templates` directory.

**Configuration Options:**

| Key       | Description                                |
|-----------|--------------------------------------------|
| `title`   | Template label (supports LLL: references)  |
| `icon`    | TYPO3 icon identifier for the dropdown     |
| `actions` | Array of enabled actions for this template |

**Available Actions:**

Setting `actions` limits which actions are shown in the module header for the selected template.

| Action              | Description                        |
|---------------------|------------------------------------|
| `templateSelection` | Template switcher in View dropdown |
| `showColumns`       | Column selector in View dropdown   |
| `download`          | Download button                    |
| `toggleFilters`     | Filter toggle button               |
| `tableSelection`    | Table selection menu               |
| `pidSelection`      | Page selection menu                |
| `languageSelection` | Language selection menu            |
| `newRecord`         | New record button                  |

**Table-Specific Templates:**

For controllers managing multiple tables, return different templates per table:

```php
protected function getTemplateConfigurations(): array
{
    $tableName = $this->getTableName();

    return match ($tableName) {
        'tx_news_domain_model_news' => [
            'Default' => ['title' => 'News List', 'icon' => 'actions-list'],
            'Cards' => ['title' => 'News Cards', 'icon' => 'actions-menu'],
        ],
        'tx_news_domain_model_tag' => [
            'Default' => ['title' => 'Tag List', 'icon' => 'actions-list'],
        ],
        default => [
            'Default' => ['title' => 'List', 'icon' => 'actions-list'],
        ],
    };
}
```

### Record Sources (Multiple Directories & Sites)

By default the module collects records from the configured `getRecordPid()` page **and its direct child pages**. To aggregate records from
several, completely unrelated folders — optionally including their subpages, and even across multiple sites (mandants) — override
`getRecordSources()` and return a list of `RecordSource` objects:

```php
use Xima\XimaTypo3Recordlist\Controller\AbstractBackendController;
use Xima\XimaTypo3Recordlist\Dto\RecordSource;

class NewsController extends AbstractBackendController
{
    protected function getRecordSources(): array
    {
        return [
            new RecordSource(pid: 15, includeSubpages: true), // folder + all subpages (recursive)
            new RecordSource(pid: 42),                         // single folder, no subpages
            new RecordSource(pid: 118, includeSubpages: true, depth: 1), // folder + direct children only
        ];
    }
}
```

| Argument          | Default      | Description                                                              |
|-------------------|--------------|--------------------------------------------------------------------------|
| `pid`             | *(required)* | The page/folder UID to collect records from                              |
| `includeSubpages` | `false`      | Whether to also collect records from descendant pages                    |
| `depth`           | `100`        | Maximum recursion depth when `includeSubpages` is `true` (`1` = direct children) |

**Behaviour:**

- Pages are filtered by the backend user's permissions — inaccessible pages are silently skipped.
- When more than one page is accessible, a **directory dropdown** appears in the doc header to filter the list per page, and the **new record** button opens a modal to choose the target page (including the root/first page).
- When the resolved pages span **more than one site**, labels in the dropdown and the new-record modal are **prefixed with the site title** (e.g. `Site A › News`), because folders can share the same name across sites.

### Modifying Records

Add computed fields or transform data by overriding the `modifyRecord()` method:

```php
class UserController extends AbstractBackendController
{
    protected function modifyRecord(array &$record): void
    {
        // Add computed field
        $record['fullName'] = $record['first_name'] . ' ' . $record['last_name'];

        // Format date
        $record['formatted_date'] = date('Y-m-d', $record['crdate']);
    }
}
```

### Custom Filters

#### Default Filters

Configure filter values that are pre-filled when the module is opened for the first time and after a reset. Override `getDefaultFilters()` in your controller:

```php
class NewsController extends AbstractBackendController
{
    protected function getDefaultFilters(): array
    {
        return [
            'author' => ['value' => 'Ruby Bennett', 'expr' => 'eq'],
        ];
    }
}
```

Each entry maps a field name to `value` (required), `expr` (optional, defaults to equals) and, for date ranges, `valueEnd`. All standard filter expressions are supported: `eq`, `neq`, `like`, `notLike`, `lt`, `gt`, `in`, `notIn`, and `between` for date filters only. Date values accept anything `strtotime()` understands, e.g. `-30 days`. A default needs a filter element to be shown and removed in, so a default for a field without one, such as `uid`, throws an exception. The [DefaultFiltersController](Classes/Controller/Example/DefaultFiltersController.php) example sets one default per filter element and shows the value format each one expects.

A default is an initial value, not an enforced constraint:

- It is visible in its filter, which is always rendered, even when its column is hidden.
- Removing it (emptying the field or clicking the clear icon) removes it from the query, and it stays removed on later visits.
- While the field is empty, a revert icon in the place of the clear icon puts the default back. Like clearing, this changes the form only; the list updates on the next search.
- The reset and reset view buttons bring all defaults back.

Constraints that must always apply belong in `modifyQueryBuilder()` instead (see below).

#### Filter Visibility Independent of Columns

Show a filter for a field without displaying its column in the table. Set `filterVisible` on any column in `modifyTableConfiguration()`:

```php
class NewsController extends AbstractBackendController
{
    protected function modifyTableConfiguration(): void
    {
        // Show categories filter even when the categories column is hidden
        $this->tableConfiguration['your-table-name']['columns']['categories']['filterVisible'] = true;
    }
}
```

With `filterVisible = true`, the filter remains in the filter panel regardless of whether the user has toggled the column off via column management. This is useful when you want filtering capability for a field without cluttering the table view.

#### Modify Query Builder Filters

Add custom filter options by modifying the query builder:

```php
class UserController extends AbstractBackendController
{
    protected function modifyQueryBuilder(): void
    {
        $body = $this->request->getParsedBody();

        // Add custom date filter
        if (!empty($body['register_date'])) {
            $registerDate = new \DateTime($body['register_date']);
            $this->additionalConstraints[] = $this->queryBuilder->expr()->gte(
                'register_date',
                $registerDate->getTimestamp()
            );
        }

        // Add custom status filter
        if (!empty($body['status'])) {
            $this->additionalConstraints[] = $this->queryBuilder->expr()->eq(
                'status',
                $this->queryBuilder->createNamedParameter($body['status'])
            );
        }
    }
}
```

### Column Configuration

#### Configure Default Columns

Set which columns appear by default and in what order:

```php
class NewsController extends AbstractBackendController
{
    protected function modifyTableConfiguration(): void
    {
        $this->tableConfiguration['your-table-name']['columns']['fal_media']['defaultPosition'] = 2;
        $this->tableConfiguration['your-table-name']['columns']['author']['defaultPosition'] = 3;
        $this->tableConfiguration['your-table-name']['columns']['sitemap_changefreq']['defaultPosition'] = 4;
        $this->tableConfiguration['your-table-name']['columns']['sys_language_uid']['defaultPosition'] = 5;
        $this->tableConfiguration['your-table-name']['columns']['workspace-status']['defaultPosition'] = 6;
    }
}
```

#### Fixed Columns

The extension provides two fixed columns that appear before configurable columns:

- **Checkbox Column**: Enables row selection for batch operations
- **Icon Column**: Displays the record type icon with automatic language indentation

Both columns can be disabled per table:

```php
class FilesController extends AbstractBackendController
{
    protected function modifyTableConfiguration(): void
    {
        // Hide icon column
        $this->tableConfiguration['sys_file_metadata']['showIconColumn'] = false;

        // Hide checkbox column
        $this->tableConfiguration['sys_file_metadata']['showCheckboxColumn'] = false;
    }
}
```

#### Special Columns

The extension automatically adds special columns that users can enable via the column selector:

- **UID Column**: Displays the unique record ID
- **PID Column**: Displays the page ID where the record is stored
- **Workspace Status Column**: Shows workspace state (when workspace mode is active)

These columns are disabled by default but can be activated:

```php
class NewsController extends AbstractBackendController
{
    protected function modifyTableConfiguration(): void
    {
        // Show UID column by default
        $this->tableConfiguration['tx_news_domain_model_news']['columns']['uid']['active'] = true;
        $this->tableConfiguration['tx_news_domain_model_news']['columns']['uid']['defaultPosition'] = 2;

        // Show PID column by default
        $this->tableConfiguration['tx_news_domain_model_news']['columns']['pid']['active'] = true;
        $this->tableConfiguration['tx_news_domain_model_news']['columns']['pid']['defaultPosition'] = 3;
    }
}
```

#### Enable Inline Editing

Make specific columns editable inline by assigning a partial:

```php
class UserController extends AbstractBackendController
{
    protected function modifyTableConfiguration(): void
    {
        // Enable inline editing for title field
        $this->tableConfiguration['your-table-name']['columns']['title']['partial'] = 'TextInlineEdit';

        // Enable inline editing for description
        $this->tableConfiguration['your-table-name']['columns']['description']['partial'] = 'TextInlineEdit';
    }
}
```

### Custom Actions

#### Adding View/Preview Actions

The view button is automatically displayed if [TCEMAIN.preview](https://docs.typo3.org/permalink/t3tsref:pagetcemain-preview) is configured
for your table.

To manually add view URLs:

```php
class UserController extends AbstractBackendController
{
    protected function modifyPaginatedRecords(): void
    {
        parent::modifyPaginatedRecords();

        foreach ($this->records as &$record) {
            // Add custom frontend URL
            $record['_previewUrl'] = 'https://example.com/user/' . $record['uid'];
        }
    }
}
```

#### Actions per Record

Every record gets a copy of the table's `groupActions` and `actions` as `_groupActions` and
`_actions`. Each row renders its own list, so you can remove or add action names (partial names
in `Partials/Actions/`) per record in `modifyPaginatedRecords()`, after the parent call. The
actions column itself only shows when the table has at least one action. This only hides the
buttons; enforce the permission itself in a DataHandler hook.

```php
class EventController extends AbstractBackendController
{
    protected function modifyPaginatedRecords(): void
    {
        parent::modifyPaginatedRecords();

        foreach ($this->records as &$record) {
            if ($record['status'] === 'live') {
                $record['_groupActions'] = array_values(array_diff($record['_groupActions'], ['HiddenToggle', 'Delete']));
            }
        }
        unset($record);
    }
}
```

#### Grouping Actions into Dropdowns

Translation and workspace row actions are collapsed into dropdowns to keep the action
column narrow. The grouping is markup-driven — `recordlist-action-groups.js` discovers the
groups from the DOM and needs no change to support a new one.

To switch the dropdowns off for a table and render every action as a plain button in the
bar. The workflow actions (`actions`) then form their own button group beside the
per-record ones (`groupActions`), and the icon-only workflow buttons carry a visible label
instead of a tooltip:

```php
class NewsController extends AbstractBackendController
{
    protected function modifyTableConfiguration(): void
    {
        $this->tableConfiguration['tx_news_domain_model_news']['enableActionGroups'] = false;
    }
}
```

To add a group (e.g. `publishing`):

1. **Add a dropdown shell** in your `ActionGroupDropdowns.html` partial, marked with
`data-action-group-menu="publishing"` and containing an empty
`<ul class="dropdown-menu recordlist-action-group-menu"></ul>`.
2. **Tag the actions** that belong in it with `data-action-group="publishing"`.
3. **Add a presence-hide rule** to your CSS so the empty shell stays hidden — and the
column width stays stable on first paint — when a row has no such action:

```css
.recordlist-actions:not(:has([data-action-group="publishing"])) [data-action-group-menu="publishing"] {
    display: none;
}
```

On load the module moves every `[data-action-group="X"]` action from the bar into the shell
whose `data-action-group-menu` is `X`, adds a text label (from the action's `title`), and
strips the now-redundant tooltip.

## Documentation

- 📋 [Changelog](CHANGELOG.md) - See what's new in each version
- 🔄 [Migration Guide](MIGRATION.md) - Upgrading from 13.x to 14.x
- 📁 [Example Controllers](Classes/Controller/Example) - Working implementation examples

## Contributing

Contributions are welcome! See [CONTRIBUTING.md](CONTRIBUTING.md) for development setup and guidelines.

## License

This extension is licensed under [GPL-2.0-or-later](LICENSE).

## Credits

Developed and maintained by [XIMA Media GmbH](https://www.xima.de).

---

**Found this extension helpful?** Please star ⭐ the repository!
