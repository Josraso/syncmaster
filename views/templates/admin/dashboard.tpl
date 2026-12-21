<div class="row">
    <div class="col-lg-6">
        <div class="panel">
            <div class="panel-heading"><i class="icon-info-circle"></i> Estado</div>
            <table class="table">
                <tr><td>PrestaShop</td><td><strong>{$sm_ps_version|escape:'html':'UTF-8'}</strong></td></tr>
                <tr><td>PHP</td><td><strong>{$sm_php_version|escape:'html':'UTF-8'}</strong></td></tr>
                {if $sm_role == 'master'}
                    <tr><td>Cola pendiente</td><td><span class="badge">{$sm_queue.pending|intval}</span></td></tr>
                    <tr><td>Enviándose ahora</td><td><span class="badge">{$sm_queue.processing|intval}</span></td></tr>
                    <tr><td>Fallidos (agotados los reintentos)</td><td><span class="badge{if $sm_queue.failed} badge-danger{/if}">{$sm_queue.failed|intval}</span></td></tr>
                {else}
                    <tr><td>Último producto recibido</td><td><strong>{$sm_last_received|escape:'html':'UTF-8'}</strong></td></tr>
                    <tr><td>Productos con cambios propios protegidos</td><td>
                        <a href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=protected"><span class="badge">{$sm_protected|intval}</span></a>
                    </td></tr>
                {/if}
            </table>
            {if $sm_role == 'master'}
                <div class="panel-footer">
                    <button type="button" class="btn btn-default" data-sm-run-queue="{$sm_base|escape:'html':'UTF-8'}">
                        <i class="icon-play"></i> Procesar cola ahora
                    </button>
                    <span data-sm-run-queue-result style="margin-left:10px"></span>
                </div>
            {/if}
        </div>
    </div>
    <div class="col-lg-6">
        <div class="panel">
            <div class="panel-heading"><i class="icon-link"></i> {if $sm_role == 'master'}Tiendas hijas{else}Conexión con la maestra{/if}</div>
            {if $sm_connections}
                <table class="table">
                    <thead><tr><th>Nombre</th><th>Estado</th><th>Último envío</th><th></th></tr></thead>
                    <tbody>
                    {foreach from=$sm_connections item=c}
                        <tr>
                            <td>{$c.name|escape:'html':'UTF-8'}<br><small class="text-muted">{$c.remote_url|escape:'html':'UTF-8'}</small></td>
                            <td>
                                {if $c.active}<span class="label label-success">Activa</span>{else}<span class="label label-default">Desactivada</span>{/if}
                                {if $c.last_error}<br><small class="text-danger">{$c.last_error|truncate:80|escape:'html':'UTF-8'}</small>{/if}
                            </td>
                            <td>{$c.last_sync_fmt|escape:'html':'UTF-8'}</td>
                            <td><button type="button" class="btn btn-default btn-xs" data-sm-ping="{$sm_base|escape:'html':'UTF-8'}" data-id="{$c.id_connection|intval}">Probar</button>
                                <span data-sm-ping-result="{$c.id_connection|intval}"></span></td>
                        </tr>
                    {/foreach}
                    </tbody>
                </table>
            {else}
                <p>Aún no hay ninguna. <a href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=connections&amp;sm_action=add">{if $sm_role == 'master'}Añadir una tienda hija{else}Conectar con la maestra{/if}</a></p>
            {/if}
        </div>
    </div>
</div>

{if $sm_role == 'master'}
    <div class="panel">
        <div class="panel-heading"><i class="icon-time"></i> Tarea programada (cada minuto)</div>
        <p>Envía la cola y continúa la carga inicial aunque no tengas el panel abierto. En Plesk: Tareas programadas &gt; Añadir tarea, cada minuto.</p>
        <p><strong>Por URL</strong> (también en PrestaShop 8.1 y 9):</p>
        <div class="input-group" style="margin-bottom:8px">
            <input type="text" class="form-control" readonly id="sm-cron-url" value="{$sm_cron_url|escape:'html':'UTF-8'}">
            <span class="input-group-btn"><button type="button" class="btn btn-default" data-sm-copy="sm-cron-url"><i class="icon-copy"></i> Copiar</button></span>
        </div>
        <p><small>Con wget: <code>wget -q -O /dev/null "{$sm_cron_url|escape:'html':'UTF-8'}"</code> · con curl: <code>curl -s "{$sm_cron_url|escape:'html':'UTF-8'}" &gt; /dev/null</code></small></p>
        <p><strong>Por comando</strong> (Ejecutar un comando): <code>{$sm_cron_cli|escape:'html':'UTF-8'}</code></p>
    </div>
{/if}

<div class="panel">
    <div class="panel-heading"><i class="icon-warning"></i> Últimos errores</div>
    {if $sm_errors}
        <table class="table">
            <thead><tr><th>Fecha</th><th>Conexión</th><th>Qué</th><th>Motivo</th></tr></thead>
            <tbody>
            {foreach from=$sm_errors item=e}
                <tr>
                    <td>{$e.date|escape:'html':'UTF-8'}</td>
                    <td>{$e.connection_name|escape:'html':'UTF-8'}</td>
                    <td>{$e.entity_type|escape:'html':'UTF-8'} {if $e.entity_id}#{$e.entity_id|intval}{/if}</td>
                    <td>{$e.message|escape:'html':'UTF-8'}</td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p class="text-muted">Sin errores recientes.</p>
    {/if}
</div>
