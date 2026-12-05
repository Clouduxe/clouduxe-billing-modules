{* The client area's Server widget, read only. Every value is plain text and escaped here. *}
<div class="clouduxe-server">
{if !$cx.ready}
    <p>{$cx.message|escape:'html'}</p>
{else}
    <table class="table">
        <tr><th>Status</th><td>{$cx.status|escape:'html'}</td></tr>
        {foreach from=$cx.fields key=label item=value}
            <tr><th>{$label|escape:'html'}</th><td>{$value|escape:'html'}</td></tr>
        {/foreach}
        {if $cx.usage}
            <tr><th>Traffic this period</th><td>{$cx.usage.used|escape:'html'} / {$cx.usage.allowance|escape:'html'}</td></tr>
        {/if}
    </table>
{/if}
</div>
