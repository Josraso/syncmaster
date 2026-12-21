{if $sm_connections|@count > 1}
    <div class="btn-group" style="margin-bottom:10px">
        {foreach from=$sm_connections item=c}
            <a class="btn btn-default{if $c.id_connection == $sm_conn.id_connection} active{/if}"
               href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section={$sm_section|escape:'url'}&amp;id_connection={$c.id_connection|intval}">{$c.name|escape:'html':'UTF-8'}</a>
        {/foreach}
    </div>
{/if}
