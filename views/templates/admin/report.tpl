{*
 * Migration check report. Every dynamic value is escaped: paths and module names come
 * from the filesystem and the database.
 *}
<div class="glmc panel">
  <h3 class="glmc__heading">{l s='Migration check' mod='glmigrationcheck'}</h3>

  {if $glmc_levels}
    <form class="glmc__form" method="post" action="{$glmc_action|escape:'htmlall':'UTF-8'}" data-glmc-form>
      <input type="hidden" name="submitGlMigrationCheck" value="1">
      <p class="glmc__intro">{l s='Choose a level to run its diagnostic. One level at a time is the safest way to migrate.' mod='glmigrationcheck'}</p>

      <ol class="glmc__path">
        <li class="glmc__start">
          <span class="glmc__level-number">{l s='You are here' mod='glmigrationcheck'}</span>
          <strong class="glmc__level-version">PrestaShop {$glmc_current_version|escape:'htmlall':'UTF-8'}</strong>
        </li>
        {foreach $glmc_levels as $level}
          <li class="glmc__step">
            <button
              type="submit"
              name="glmc_target"
              value="{$level.target|escape:'htmlall':'UTF-8'}"
              class="glmc__level{if $level.is_selected} glmc__level--{$glmc_report.status|default:'prepare'|escape:'htmlall':'UTF-8'}{/if}"
              {if $level.is_selected}aria-current="step"{/if}
            >
              <span class="glmc__level-number">{l s='Level' mod='glmigrationcheck'} {$level.number|intval}</span>
              <strong class="glmc__level-version">PrestaShop {$level.version|escape:'htmlall':'UTF-8'}</strong>
              <span class="glmc__level-action">{if $level.is_selected}{l s='Run again' mod='glmigrationcheck'}{else}{l s='Run the diagnostic' mod='glmigrationcheck'}{/if}</span>
            </button>
          </li>
        {/foreach}
      </ol>

      <p class="glmc__loading" role="status" data-glmc-loading data-text="{l s='Diagnostic in progress…' mod='glmigrationcheck'}"></p>
      <p class="glmc__hint">{l s='Read-only: nothing is changed on your shop.' mod='glmigrationcheck'} {l s='Nothing is sent outside: everything is compared on your server.' mod='glmigrationcheck'}</p>
    </form>
  {else}
    <p class="alert alert-success">{l s='Your shop already runs the last version known by this module: no level left.' mod='glmigrationcheck'}</p>
  {/if}

  <p class="glmc__support">
    <a class="btn btn-default" href="{$glmc_support_url|escape:'htmlall':'UTF-8'}">{l s='Contact support' mod='glmigrationcheck'}</a>
  </p>

  {if $glmc_error}
    <div class="alert alert-danger">{$glmc_error|escape:'htmlall':'UTF-8'}</div>
  {/if}

  {if $glmc_report}
    <div
      data-glmc-report="{$glmc_report.target|escape:'htmlall':'UTF-8'}"
      data-blocking="{$glmc_report.counts.blocking|intval}"
      data-warning="{$glmc_report.counts.warning|intval}"
    >
      <section class="glmc__summary glmc__summary--{$glmc_report.status|escape:'htmlall':'UTF-8'}">
        <p class="glmc__status">{$glmc_heading|escape:'htmlall':'UTF-8'}</p>
        <p class="glmc__advice">
          {if $glmc_report.status == 'blocked'}
            {l s='Do not update your live shop yet: some points would break it. Look for updates of your modules first, then have a developer fix the rest on a copy of the shop.' mod='glmigrationcheck'}
            <a href="#glmc-help">{l s='Need help?' mod='glmigrationcheck'}</a>
          {elseif $glmc_report.status == 'prepare'}
            {l s='No blocking point detected. Try the update on a copy of the shop first, and test the points listed below.' mod='glmigrationcheck'}
          {else}
            {l s='Make a backup and try the update on a copy of the shop before updating the live one.' mod='glmigrationcheck'}
          {/if}
        </p>

        <label class="glmc__progress-label" for="glmc_progress">{$glmc_progress.label|escape:'htmlall':'UTF-8'}</label>
        <progress class="glmc__progress" id="glmc_progress" value="{$glmc_progress.validated|intval}" max="{$glmc_progress.total|intval}"></progress>

        <p class="glmc__gain" data-glmc-gain data-text="{l s='Well done: [blocking] blocking point(s) and [warning] point(s) to check fewer than last time.' mod='glmigrationcheck'}" hidden></p>

        <ul class="glmc__figures">
          <li>PrestaShop {$glmc_report.ps_version|escape:'htmlall':'UTF-8'} → {$glmc_target_version|escape:'htmlall':'UTF-8'}</li>
          <li>PHP {$glmc_report.php_version|escape:'htmlall':'UTF-8'}</li>
          <li>{$glmc_report.overrides_count|intval} {l s='overridden classes' mod='glmigrationcheck'}</li>
          <li>{$glmc_report.modules_count|intval} {l s='third-party modules checked' mod='glmigrationcheck'}</li>
          <li class="glmc__count glmc__count--blocking">{$glmc_report.counts.blocking|intval} {l s='blocking' mod='glmigrationcheck'}</li>
          <li class="glmc__count glmc__count--warning">{$glmc_report.counts.warning|intval} {l s='to check' mod='glmigrationcheck'}</li>
        </ul>
      </section>

      <ul class="glmc__areas">
        {foreach $glmc_areas as $area}
          <li class="glmc__area glmc__area--{$area.state|escape:'htmlall':'UTF-8'}">
            <span class="glmc__area-icon" aria-hidden="true">{$area.icon|escape:'htmlall':'UTF-8'}</span>
            <span class="glmc__area-text">
              {if $area.state == 'blocked' || $area.state == 'warning'}
                <a class="glmc__area-name" href="#glmc-{$area.id|escape:'htmlall':'UTF-8'}">{$area.name|escape:'htmlall':'UTF-8'}</a>
              {else}
                <strong class="glmc__area-name">{$area.name|escape:'htmlall':'UTF-8'}</strong>
              {/if}
              <span class="glmc__area-result">{$area.result|escape:'htmlall':'UTF-8'}</span>
            </span>
          </li>
        {/foreach}
      </ul>

      {if $glmc_report.findings}
        {assign var='previous_group' value=''}
        <table class="table glmc__table">
          <thead>
            <tr>
              <th>{l s='Level of risk' mod='glmigrationcheck'}</th>
              <th>{l s='Area' mod='glmigrationcheck'}</th>
              <th>{l s='Finding' mod='glmigrationcheck'}</th>
              <th>{l s='Where' mod='glmigrationcheck'}</th>
            </tr>
          </thead>
          <tbody>
            {foreach $glmc_report.findings as $finding}
              {if $finding.group != $previous_group}
                <tr class="glmc__group glmc__group--{$finding.group|escape:'htmlall':'UTF-8'}">
                  <th colspan="4" scope="colgroup">
                    {if $finding.group == 'blocking'}{l s='Breaks the shop: fix before the migration' mod='glmigrationcheck'}{elseif $finding.group == 'move'}{l s='Overrides to move to a module' mod='glmigrationcheck'}{elseif $finding.group == 'warning'}{l s='To check on a copy of the shop' mod='glmigrationcheck'}{else}{l s='Information' mod='glmigrationcheck'}{/if}
                    {if $finding.group == 'move'}
                      <p class="glmc__group-note"><strong>{l s='Ideally, every override belongs to a module.' mod='glmigrationcheck'}</strong> {l s='PrestaShop then installs it with the module, and removes it when the module is disabled or uninstalled. An override copied by hand into /override is followed by nobody and stays there, even when it is no longer needed.' mod='glmigrationcheck'}</p>
                    {/if}
                  </th>
                </tr>
              {/if}
              <tr class="glmc__row glmc__row--{$finding.severity|escape:'htmlall':'UTF-8'}"{if $finding.is_first_of_area} id="glmc-{$finding.category|escape:'htmlall':'UTF-8'}"{/if}>
                <td>
                  <span class="glmc__badge glmc__badge--{$finding.severity|escape:'htmlall':'UTF-8'}">
                    {if $finding.severity == 'blocking'}{l s='Blocking' mod='glmigrationcheck'}{elseif $finding.severity == 'warning'}{l s='To check' mod='glmigrationcheck'}{else}{l s='Information' mod='glmigrationcheck'}{/if}
                  </span>
                </td>
                <td>
                  {if $finding.category == 'environment'}
                    {l s='Environment' mod='glmigrationcheck'}
                  {elseif $finding.category == 'override'}
                    {l s='Override' mod='glmigrationcheck'}
                  {elseif $finding.category == 'module'}
                    {l s='Module' mod='glmigrationcheck'}
                  {elseif $finding.category == 'database'}
                    {l s='Database' mod='glmigrationcheck'}
                  {elseif $finding.category == 'files'}
                    {l s='Core files' mod='glmigrationcheck'}
                  {else}
                    {l s='Theme' mod='glmigrationcheck'}
                  {/if}
                </td>
                <td>
                  <strong>{$finding.title|escape:'htmlall':'UTF-8'}</strong>
                  <p class="glmc__detail">{$finding.detail|escape:'htmlall':'UTF-8'}</p>
                </td>
                <td>{if $finding.location}<code class="glmc__location">{$finding.location|escape:'htmlall':'UTF-8'}</code>{/if}</td>
              </tr>
              {assign var='previous_group' value=$finding.group}
            {/foreach}
          </tbody>
        </table>
      {/if}

      <aside class="glmc__cta" id="glmc-help">
        <p class="glmc__cta-title">{l s='Need help with your migration?' mod='glmigrationcheck'}</p>
        <p>{l s='Overrides to rewrite, modules to replace, data and URLs to keep: I handle PrestaShop migrations to 8 and 9, fully remote.' mod='glmigrationcheck'}</p>
        <a class="btn btn-default" href="{$glmc_booking_url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener">{l s='Book a 30-minute call' mod='glmigrationcheck'}</a>
      </aside>
    </div>
  {/if}
</div>
