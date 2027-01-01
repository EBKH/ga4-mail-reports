# GA4 Mail Reports

Servicio PHP CLI que consulta una propiedad de Google Analytics 4, genera un informe diario en español y lo envía por correo en HTML y texto. Cada instalación selecciona el sitio, los dominios, el destinatario y el horario en `private/report.ini`. Puedes instalar una instancia por sitio con el mismo código.

## 1. Preparar el servidor

Necesitas PHP CLI 8.1 o posterior con `curl`, `openssl`, `mbstring` y `pdo_sqlite`, almacenamiento local con bloqueo de archivos y un transporte local compatible con sendmail. `proc_open` debe estar disponible para el envío. GD es opcional y permite incluir el diagrama de recorridos como imagen. El lanzador busca un PHP compatible en rutas habituales, incluidas las de cPanel. Si el binario está en otra ruta, invoca directamente `/ruta/a/php /ruta/a/app/report.php` en los ejemplos.

Desde el repositorio, prepara una raíz privada fuera del directorio público del servidor. El ejemplo usa `$HOME/CRON/ga4-report-ejemplo`. Si el repositorio está en otro equipo, transfiere los mismos archivos a `app/`.

```sh
umask 077
root="$HOME/CRON/ga4-report-ejemplo"
mkdir -p "$root/app" "$root/private" "$root/storage"
chmod 700 "$root" "$root/app" "$root/private" "$root/storage"
cp .env.example report.php run.sh schema.sql "$root/app/"
cp -R src "$root/app/"
test -e "$root/private/report.ini" || cp "$root/app/.env.example" "$root/private/report.ini"
chmod 600 "$root/private/report.ini"
/bin/sh "$root/app/run.sh" --offline-check
```

`app/` contiene el código, `private/` la configuración y las credenciales, y `storage/` el historial, los registros y las vistas previas. Para operar varios sitios, repite la instalación con una raíz por sitio o usa un mismo `app/` con un INI distinto por ejecución mediante `GA4_REPORT_CONFIG=/ruta/privada/report.ini`. En ese caso configura un `STATE_DIR` absoluto, privado y distinto para cada sitio.

## 2. Autorizar el acceso a GA4

1. Habilita Google Analytics Data API en el proyecto de Google Cloud de la cuenta de servicio.
2. Añade el correo de la cuenta de servicio con el rol **Lector** en la propiedad GA4 del sitio.
3. Guarda el JSON de la cuenta en `private/ga4.json` con permisos `600`. `GA4_KEY` permite indicar una ruta absoluta alternativa. Conserva las credenciales fuera de `app/` y de Git.
4. En la administración de GA4, copia el ID numérico y la zona horaria de la propiedad. En los informes se usa el día anterior en esa zona, salvo que se indique `--date`.

## 3. Configurar el sitio y el correo

Edita `private/report.ini` con valores del sitio. Sustituye los siguientes datos de ejemplo y conserva `PRODUCTION=no` durante la validación.

```ini
SITE_NAME="Estudio Ejemplo"
GA4_PROPERTY_ID=123456789
GA4_ALLOWED_HOSTS=ejemplo.com,www.ejemplo.com
GA4_REPORT_TZ=Europe/Madrid
REPORT_SCHEDULE_TZ=Europe/Madrid
REPORT_SEND_TIME=08:00
REPORT_TO=informes@ejemplo.com
MAIL_FROM=analitica@ejemplo.com
MAIL_FROM_NAME="Analítica de Estudio Ejemplo"
MAIL_ADAPTER=/usr/sbin/sendmail
PRODUCTION=no
```

- `GA4_ALLOWED_HOSTS` acepta uno o más nombres de host exactos separados por comas. Incluye cada subdominio que quieras medir. Escribe solo el host, sin protocolo, puerto, ruta ni comodines. Usa Punycode para dominios internacionalizados. El mismo filtro se aplica a los agregados de GA4 y a los recorridos de BigQuery.
- `GA4_REPORT_TZ` debe coincidir con la zona que devuelve la propiedad. `REPORT_SCHEDULE_TZ` y `REPORT_SEND_TIME` determinan cuándo se ejecuta el cron, independientemente de la zona de GA4.
- `REPORT_TO` admite una dirección de destino. `MAIL_FROM` debe ser una dirección autorizada por el servidor y se usa como remitente del mensaje y del sobre. `MAIL_ADAPTER` es la ruta absoluta a un ejecutable compatible con `sendmail -i -t -f REMITENTE`.
- `EVENT_MAP` es opcional. Ejemplo en una línea del INI: `EVENT_MAP={"phone":"llamada_confirmada","whatsapp":"@link","form":"formulario_enviado","signup":"registro_completado"}`. Usa nombres de eventos que hayas verificado en esa propiedad. Un evento personalizado reemplaza el conteo por enlace para ese objetivo. Con el mapa vacío se clasifican los clics observados en enlaces telefónicos y de WhatsApp.
- `STATE_DIR` puede quedar vacío en una instalación por raíz. Se usa el directorio `storage/` al lado de `private/`.

## 4. Activar funciones opcionales

### Recorridos por página en BigQuery

Los totales vienen de la Data API. Para añadir el desglose de sesiones y el diagrama de recorridos, necesitas una [exportación de eventos de GA4 a BigQuery](https://support.google.com/analytics/answer/9358801?hl=es). Establece `BIGQUERY_PROJECT` con el ID del proyecto de la exportación y `BIGQUERY_LOCATION` con la ubicación del dataset. El dataset se deriva como `analytics_<GA4_PROPERTY_ID>`. Da a la misma cuenta de servicio permiso de lectura del dataset y de creación de trabajos de consulta en el proyecto. `BIGQUERY_MAX_BYTES_BILLED` limita los bytes facturables por consulta y el valor predeterminado es `104857600`. Deja `BIGQUERY_PROJECT` vacío para usar solo los agregados.

Por cada página se muestran las sesiones que la visitaron, incluso si entraron por otra ruta. Para páginas con hasta diez sesiones se muestran el recorrido, el tiempo registrado en la página y en la sesión y el estado de interacción. El diagrama agrupa la primera página y la siguiente página distinta de las sesiones que empezaron ese día. El correo en texto y los servidores sin GD muestran los recuentos del diagrama como texto.

La consulta usa las tablas diarias o intradía disponibles y consulta los días contiguos para recuperar sesiones que cruzan medianoche. Si la exportación aún no permite reconciliar las vistas con la Data API, se conserva el agregado de la página y se indica que el recorrido no está disponible. Los identificadores de visitantes y sesiones se usan dentro de BigQuery. El informe recibe rutas saneadas y números locales.

### Análisis con Gemini

Deja `GEMINI_FREE_CONFIRMED=no` para usar el resumen automático. Para activar Gemini, comprueba que el modelo y el uso estén cubiertos por el nivel gratuito de tu proyecto. Guarda la clave en `private/gemini.key` con permisos `600` o indica otra ruta absoluta con `GEMINI_KEY_FILE`. Configura `GEMINI_MODEL` y establece `GEMINI_FREE_CONFIRMED=yes`.

Gemini recibe agregados, sin rutas, destinos ni identificadores. La aplicación verifica las comparaciones y publica el resumen automático si falla la validación o el servicio. Las vistas previas y los envíos comparten una reserva de análisis por día en la zona de programación.

## 5. Validar y programar

```sh
/bin/sh "$root/app/run.sh" --health-check
/bin/sh "$root/app/run.sh" --dry-run
/bin/sh "$root/app/run.sh" --test-send
```

- `--health-check` comprueba la zona y las consultas de GA4, la cobertura de BigQuery si se activó y la configuración del correo. Si devuelve `review_queries`, revisa qué consultas tienen cobertura limitada.
- `--dry-run` deja `preview-AAAA-MM-DD.html`, `.txt` y `.json` en `storage/`. Puedes añadir `--date=AAAA-MM-DD` con una fecha que tenga datos. Compara la vista previa con GA4 usando las mismas fechas, métricas y dominios. Si activaste BigQuery, revisa una página que reciba entradas directas y visitas desde otras páginas. Si activaste Gemini, puedes usar también `--check-gemini` para verificar el acceso al modelo.
- `--test-send` envía un mensaje marcado `(PRUEBA)` al destinatario configurado. Confirma recepción y comprueba los encabezados del mensaje, incluidos SPF, DKIM y DMARC. La aceptación del transporte local y la recepción se comprueban por separado. El historial evita repetir un envío de prueba para la misma propiedad, fecha y dirección.

En Cron Jobs o en el crontab del usuario, usa una ruta absoluta y una frecuencia que incluya el minuto de `REPORT_SEND_TIME`. Para `08:00`, esta entrada revisa el reloj cada cinco minutos y actúa durante el minuto configurado en `REPORT_SCHEDULE_TZ`.

```cron
*/5 * * * * /bin/sh /home/USUARIO/CRON/ga4-report-ejemplo/app/run.sh --scheduled --test-send
```

Tras recibir la prueba programada, establece `PRODUCTION=yes` y quita `--test-send` del cron. Para pausar los envíos, deshabilita la entrada y vuelve a `PRODUCTION=no`. Mantén visibles los errores del cron y revisa los registros privados `report-AAAA-MM-DD.log`.

SQLite conserva el historial y las reservas de entrega en `storage/history.sqlite`. Para migrar **la misma instalación**, conserva su directorio de estado y copia la base de datos con el proceso detenido. Los estados `sending` y `delivery_unknown` bloquean nuevos intentos. Comprueba el `Message-ID` en el transporte y con el destinatario antes de reconciliar una entrega. Las vistas previas y los informes se purgan tras 365 días y los registros tras 30, salvo que ajustes `HISTORY_DAYS` y `LOG_DAYS`.

## Publicación opcional por FTPS

Puedes sustituir la copia manual de `app/` por el workflow **Validar y publicar por FTPS**. Crea un entorno de GitHub y una cuenta FTPS dedicada a `app/` por cada instalación. En cada entorno define los secretos `FTP_SERVER` (hostname del certificado), `FTP_USERNAME` y `FTP_PASSWORD`. Añade `FTP_REMOTE_DIR` como variable con la ruta de `app/` que ve esa cuenta, o `/` si su raíz ya es `app/`.

Elige un identificador ASCII propio de la instalación y ponlo en la variable `FTP_DEPLOY_TARGET` y en el archivo remoto `app/.report-target`. Ejemplo de creación en el servidor:

```sh
printf '%s\n' 'ga4-report-ejemplo/app' > "$root/app/.report-target"
```

Ejecuta el workflow desde la rama predeterminada, selecciona el entorno en `target` y marca `publish`. Repite la ejecución para el siguiente sitio. Usa un marcador distinto por entorno para que el publicador detecte una cuenta o ruta cruzada. Los pushes ejecutan las pruebas. El publicador comprueba el marcador y cada transferencia, y actualiza solo los archivos del runtime. Conserva `private/` y `storage/` fuera de `app/`. Si una publicación se interrumpe y queda `app/.deploying`, repite la publicación completa antes de volver a ejecutar el informe.

## Pruebas locales

Ejecuta `bash tests/check.sh` desde la raíz del repositorio con PHP y Python 3. Las pruebas usan datos sintéticos y simulan las consultas a Google, el correo y la publicación FTPS.

En macOS puedes revisar la presentación del correo en tres anchos con `mkdir -p var && php tests/run.php var && swift tests/layout.swift var/ejemplo.html var/mobile.png`.
