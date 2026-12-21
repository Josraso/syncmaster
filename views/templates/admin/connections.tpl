<div class="panel">
    <div class="panel-heading">
        <i class="icon-link"></i> {if $sm_role == 'master'}Tiendas hijas{else}Conexión con la maestra{/if}
        <span class="panel-heading-action">
            <a class="list-toolbar-btn" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=connections&amp;sm_action=add" title="Añadir">
                <i class="process-icon-new"></i>
            </a>
        </span>
    </div>
    {if $sm_connections}
        <table class="table">
            <thead><tr>
                <th>Nombre</th><th>Dirección</th><th>Modo de ID</th><th>Estado</th><th>Último envío</th>
                {if $sm_role == 'master'}<th>En cola</th>{/if}<th class="text-right">Acciones</th>
            </tr></thead>
            <tbody>
            {foreach from=$sm_connections item=c}
                <tr>
                    <td><strong>{$c.name|escape:'html':'UTF-8'}</strong></td>
                    <td><small>{$c.remote_url|escape:'html':'UTF-8'}</small></td>
                    <td>{if $c.id_mode == 'shared'}<span class="label label-warning">Compartido</span>{else}<span class="label label-info">Libre</span>{/if}</td>
                    <td>
                        <a href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=connections&amp;sm_action=toggle&amp;id_connection={$c.id_connection|intval}">
                            {if $c.active}<span class="label label-success">Activa</span>{else}<span class="label label-default">Desactivada</span>{/if}
                        </a>
                        {if $c.last_error}<br><small class="text-danger">{$c.last_error|truncate:90|escape:'html':'UTF-8'}</small>{/if}
                    </td>
                    <td>{$c.last_sync_fmt|escape:'html':'UTF-8'}</td>
                    {if $sm_role == 'master'}<td><span class="badge">{$c.pending|intval}</span>{if $c.failed} <span class="badge badge-danger" title="Fallidos">{$c.failed|intval}</span>{/if}</td>{/if}
                    <td class="text-right">
                        <div class="btn-group">
                            <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=connections&amp;sm_action=edit&amp;id_connection={$c.id_connection|intval}"><i class="icon-pencil"></i> Editar</a>
                            <button type="button" class="btn btn-default btn-sm" data-sm-ping="{$sm_base|escape:'html':'UTF-8'}" data-id="{$c.id_connection|intval}"><i class="icon-signal"></i> Probar</button>
                            {if $sm_role == 'master'}
                                <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=connections&amp;sm_action=resend_all&amp;id_connection={$c.id_connection|intval}"
                                   data-sm-confirm="Se van a poner en cola todos los productos de esta tienda para reenviarlos. ¿Seguir?"><i class="icon-refresh"></i> Reenviar todo</a>
                            {else}
                                <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=connections&amp;sm_action=request_resync&amp;skip_images=1&amp;id_connection={$c.id_connection|intval}"
                                   data-sm-confirm="La maestra volverá a enviar todo el catálogo (sin imágenes). ¿Seguir?"><i class="icon-download"></i> Pedir carga completa</a>
                            {/if}
                            <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=connections&amp;sm_action=delete&amp;id_connection={$c.id_connection|intval}"
                               data-sm-confirm="Se borrará la conexión, su cola y sus emparejamientos de productos (los productos no se borran). ¿Seguir?"><i class="icon-trash"></i></a>
                        </div>
                        <div data-sm-ping-result="{$c.id_connection|intval}" style="margin-top:4px"></div>
                    </td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p>{if $sm_role == 'master'}Aún no hay tiendas hijas. Añade una con el botón <strong>+</strong>.{else}Esta tienda aún no está conectada. Pulsa <strong>+</strong> y pega el código de conexión de la maestra.{/if}</p>
    {/if}
</div>
