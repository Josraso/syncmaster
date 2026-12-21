<div class="panel" id="sm-root" data-sm-base="{$sm_base|escape:'html':'UTF-8'}">
    <div class="panel-heading">
        <i class="icon-refresh"></i> SyncMaster Pro {$sm_version|escape:'html':'UTF-8'}
        <span class="label {if $sm_role == 'master'}label-primary{else}label-info{/if}" style="margin-left:8px">
            {if $sm_role == 'master'}Tienda MAESTRA{else}Tienda HIJA{/if}
        </span>
    </div>
    <ul class="nav nav-pills">
        {foreach from=$sm_tabs key=key item=label}
            <li{if $key == $sm_current} class="active"{/if}>
                <a href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section={$key|escape:'url'}">{$label|escape:'html':'UTF-8'}</a>
            </li>
        {/foreach}
    </ul>
</div>
