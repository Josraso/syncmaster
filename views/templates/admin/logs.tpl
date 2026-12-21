<div class="panel">
    <div class="panel-heading"><i class="icon-inbox"></i> Cola
        <span class="badge">{$sm_queue.pending|intval} pendientes</span>
        <span class="badge">{$sm_queue.failed|intval} fallidos</span>
    </div>
    {if $sm_role == 'master'}
        <p>
            <button type="button" class="btn btn-default" data-sm-run-queue><i class="icon-refresh"></i> Procesar la cola ahora</button>
            {if $sm_queue.failed}
                <a class="btn btn-default" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=logs&amp;sm_action=retry_all"><i class="icon-repeat"></i> Reintentar fallidos</a>
                <a class="btn btn-default" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=logs&amp;sm_action=clear_failed" data-sm-confirm="¿Quitar de la cola los envíos fallidos? No se reintentarán."><i class="icon-trash"></i> Borrar fallidos</a>
            {/if}
            <span data-sm-run-queue-result></span>
        </p>
    {/if}
    {if $sm_failed}
        <table class="table">
            <thead><tr><th>Fecha</th><th>Tienda</th><th>Qué</th><th>Intentos</th><th>Motivo</th></tr></thead>
            <tbody>
            {foreach from=$sm_failed item=f}
                <tr>
                    <td><small>{$f.date|escape:'html':'UTF-8'}</small></td>
                    <td>{$f.connection_name|escape:'html':'UTF-8'}</td>
                    <td>{$f.entity_type|escape:'html':'UTF-8'} #{$f.entity_id|intval}{if $f.id_product_attribute} ({$f.id_product_attribute|intval}){/if} — {$f.action|escape:'html':'UTF-8'}</td>
                    <td>{$f.attempts|intval}</td>
                    <td class="text-danger">{$f.error_msg|escape:'html':'UTF-8'}</td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p class="text-muted">No hay envíos fallidos.</p>
    {/if}
</div>

<div class="panel">
    <div class="panel-heading"><i class="icon-list-alt"></i> Registros <span class="badge">{$sm_logs|@count}</span>
        <span class="panel-heading-action">
            <a class="list-toolbar-btn" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=logs&amp;sm_action=clear" data-sm-confirm="¿Borrar todos los registros?" title="Borrar registros"><i class="process-icon-delete"></i></a>
        </span>
    </div>
    <form method="post" action="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=logs" class="form-inline" style="margin-bottom:10px">
        <select name="filter_connection" class="form-control">
            <option value="0">Todas las conexiones</option>
            {foreach from=$sm_connections item=c}
                <option value="{$c.id_connection|intval}"{if $sm_filter_conn == $c.id_connection} selected{/if}>{$c.name|escape:'html':'UTF-8'}</option>
            {/foreach}
        </select>
        <select name="filter_status" class="form-control">
            <option value="">Todos</option>
            <option value="success"{if $sm_filter_status == 'success'} selected{/if}>Correctos</option>
            <option value="warning"{if $sm_filter_status == 'warning'} selected{/if}>Avisos</option>
            <option value="error"{if $sm_filter_status == 'error'} selected{/if}>Errores</option>
        </select>
        <button type="submit" class="btn btn-default"><i class="icon-filter"></i> Filtrar</button>
    </form>
    {if $sm_logs}
        <table class="table">
            <thead><tr><th>Fecha</th><th>Conexión</th><th>Qué</th><th>Estado</th><th>Detalle</th><th class="text-right">ms</th></tr></thead>
            <tbody>
            {foreach from=$sm_logs item=l}
                <tr>
                    <td><small>{$l.date|escape:'html':'UTF-8'}</small></td>
                    <td>{$l.connection_name|escape:'html':'UTF-8'}</td>
                    <td>{$l.entity_type|escape:'html':'UTF-8'}{if $l.entity_id} #{$l.entity_id|intval}{/if} <small class="text-muted">{$l.action|escape:'html':'UTF-8'}</small></td>
                    <td>{if $l.status == 'success'}<span class="label label-success">bien</span>{elseif $l.status == 'warning'}<span class="label label-warning">aviso</span>{else}<span class="label label-danger">error</span>{/if}</td>
                    <td>{$l.message|escape:'html':'UTF-8'}</td>
                    <td class="text-right"><small>{$l.duration_ms|intval}</small></td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p class="text-muted">No hay registros con ese filtro.</p>
    {/if}
</div>
