{* Clouduxe service details for the client area. Variables come from Module::clientArea() under $cx. Every action is a
   POST form carrying the module's own token (cx_token); the module refuses an action without it. *}
<div class="cx-service">
    {if !$cx.ready}
        <p>{$cx.statusLabel|escape}</p>
    {else}
        <table class="table table-sm">
            <tbody>
            {foreach from=$cx.fields key=label item=value}
                <tr>
                    <th scope="row">{$label|escape}</th>
                    <td>{$value|escape}</td>
                </tr>
            {/foreach}
            {if $cx.usage}
                <tr>
                    <th scope="row">Traffic this period</th>
                    <td>{$cx.usage.used|escape} of {$cx.usage.allowance|escape}{if $cx.usage.periodEnd} (until {$cx.usage.periodEnd|escape}){/if}</td>
                </tr>
            {/if}
            </tbody>
        </table>

        {if $cx.canPower}
            <div class="cx-power">
                {foreach from=['clientRestart' => 'Restart', 'clientBoot' => 'Boot', 'clientShutdown' => 'Shut down', 'clientPoweroff' => 'Power off'] key=fn item=label}
                    <form method="post" action="clientarea.php?action=productdetails" style="display:inline">
                        <input type="hidden" name="token" value="{$token|escape}" />
                        <input type="hidden" name="cx_token" value="{$cx.formToken|escape}" />
                        <input type="hidden" name="id" value="{$serviceid|escape}" />
                        <input type="hidden" name="modop" value="custom" />
                        <input type="hidden" name="a" value="{$fn|escape}" />
                        <button type="submit" class="btn btn-default">{$label|escape}</button>
                    </form>
                {/foreach}
            </div>
        {/if}

        {if $cx.canReinstall && $cx.images}
            <div class="cx-rebuild">
                <h4>Reinstall the operating system</h4>
                <p>This erases everything on the server's disk. Please contact support for your login details afterwards.</p>
                <form method="post" action="clientarea.php?action=productdetails" onsubmit="return confirm('Reinstall erases everything on the disk. Continue?');">
                    <input type="hidden" name="token" value="{$token|escape}" />
                    <input type="hidden" name="cx_token" value="{$cx.formToken|escape}" />
                    <input type="hidden" name="id" value="{$serviceid|escape}" />
                    <input type="hidden" name="modop" value="custom" />
                    <input type="hidden" name="a" value="clientReinstall" />
                    <select name="cx_image" class="form-control" required>
                        {foreach from=$cx.images key=imageId item=imageName}
                            <option value="{$imageId|escape}">{$imageName|escape}</option>
                        {/foreach}
                    </select>
                    <button type="submit" class="btn btn-danger">Reinstall</button>
                </form>
            </div>
        {/if}

        {if $cx.canResetPassword}
            <div class="cx-password">
                <h4>Reset the root password</h4>
                <form method="post" action="clientarea.php?action=productdetails" onsubmit="return confirm('Reset the root password now?');">
                    <input type="hidden" name="token" value="{$token|escape}" />
                    <input type="hidden" name="cx_token" value="{$cx.formToken|escape}" />
                    <input type="hidden" name="id" value="{$serviceid|escape}" />
                    <input type="hidden" name="modop" value="custom" />
                    <input type="hidden" name="a" value="clientResetPassword" />
                    <button type="submit" class="btn btn-default">Reset password</button>
                </form>
            </div>
        {/if}
    {/if}
</div>
