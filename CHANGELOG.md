# Changelog — SyncMaster Pro

## 2.1.0 — 2026-12-21
- **Arreglado:** al guardar una tienda hija sin marcar ningún idioma en «Idiomas que se envían», PrestaShop 8/9 daba el error «Invalid language ISO code» y no dejaba guardar. Ahora sin idiomas marcados se envían todos, como dice la ayuda.
- Mismo arreglo en los demás formularios con listas (categorías, IVA e idiomas de la hija): si llegan vacíos ya no fallan.
- Formularios, enlaces y botones del panel con la dirección completa del back-office: en PrestaShop 9 se usa la ruta propia de la configuración de módulos, así que guardar ya no puede acabar en una página de «no encontrado».
- Actualizaciones desde el servidor de josra: panel «Actualizaciones» en Configurar y, en PrestaShop 8.1 o superior, aviso en Gestor de módulos > Actualizaciones.
- Los crons por línea de comandos no hacen nada si el módulo está desactivado.
- Mensajes de error más claros cuando la otra tienda no devuelve el motivo.

## 2.0.0 — 2026-10-24
- Rehecho: toda la configuración en Configurar (sin pestañas en el menú lateral), papel maestra o hija, código de conexión SM2.
- IVA y precio, idiomas y protección de campos por tienda hija; regla de precio por conexión.
- Cola con reintentos, stock en lotes y sin duplicados, carga inicial por fases con progreso en vivo.
- Cron por URL compatible con PrestaShop 8.1/9.

## 1.1.0 — 2026-06-30
- Filtro de idiomas por conexión, reintento automático si cURL se corta, filtro de categorías en la carga inicial.
- Arreglos de imágenes, combinaciones y duplicados en modo ID compartido; borrado de imágenes sincronizado.

## 1.0.1
- Primera versión subida al repositorio.
