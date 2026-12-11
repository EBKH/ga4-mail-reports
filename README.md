# MKM Digital Intelligence

Servicio PHP CLI para MKM Web. El repositorio se llama `ga4-mail-reports`. El PRD se conserva en privado. Consulta GA4 directamente, genera ocho secciones y entrega un único mensaje multipart a Hotmail. No expone rutas web. Producción y Gemini están desactivados por defecto.

## Infraestructura y decisiones

La aplicación consulta Gemini por HTTPS con una clave en la cabecera y usa el transporte local de correo.

cPanel ofrece Terminal y Cron Jobs bajo `/home/USUARIO`. GA4 muestra la hora de Monterrey para MKM Web. Cada respuesta debe confirmar la zona configurada. La programación usa Ciudad de México de forma independiente. SQLite guarda el historial y las reservas de envío en storage/history.sqlite. El bloqueo exclusivo serializa las escrituras del único proceso. phpMyAdmin administra bases MySQL o MariaDB. Usar ese motor requeriría un esquema, un usuario de base de datos y un adaptador de persistencia. Requiere almacenamiento local con bloqueo fiable. Si falta PDO SQLite, detener la instalación y evaluar MySQL.

| Archivo | Función |
|---|---|
| report.php | Opciones, validación, calendario, ejecución y errores seguros |
| src/Api.php | JWT de servicio, OAuth de lectura, HTTPS y reintentos |
| src/Analytics.php | Metadatos, compatibilidad, filtro de host, paginación y normalización |
| src/Report.php | Cálculos, cobertura, contactos y alertas |
| src/Gemini.php | Selección de hallazgos y acciones con respuesta estructurada y respaldo |
| src/Mail.php | Plantillas HTML y texto, MIME y transporte compatible con sendmail |
| src/Store.php y schema.sql | Historial, bloqueo, reserva de entregas y retención |
| tests/ | Datos sintéticos, integración simulada y prueba opcional de WebKit |

## Instalación de MKM en InterServer

Sustituir USUARIO por el usuario de cPanel. Toda la instalación reside fuera de los directorios web, bajo una única raíz privada.

```text
/home/USUARIO/CRON/mkm-analytics-report/
├── app/                     destino exclusivo de GitHub Actions
│   ├── .mkm-target          identificador local del destino
│   ├── .env.example         valores predeterminados sin secretos
│   ├── run.sh
│   ├── report.php
│   ├── schema.sql
│   └── src/
├── private/                 configuración administrada en el servidor
│   ├── report.ini
│   ├── ga4.json
│   └── gemini.key
└── storage/                 estado que sobrevive a cada publicación
    ├── history.sqlite
    ├── report.lock
    ├── report-AAAA-MM-DD.log
    └── preview-AAAA-MM-DD.{html,txt,json}
```

GitHub Actions usa FTPS explícito con certificado válido y una cuenta dedicada restringida a app/. No reutilizar las cuentas de los sitios. La publicación es manual y solo desde la rama predeterminada. Un push no despliega, no envía correo y no programa tareas.

1. Preparar la raíz desde Terminal de cPanel. Confirmar que no sea el document root de ningún dominio.

```sh
umask 077
cd /home/USUARIO
mkdir -p CRON/mkm-analytics-report
cd CRON/mkm-analytics-report
mkdir -p app private storage
chmod 700 . app private storage
printf 'mkm-analytics-report/app\n' > app/.mkm-target
```

2. Crear o seleccionar la cuenta FTPS exclusiva. Configurar FTP_SERVER (hostname del certificado, sin protocolo), FTP_USERNAME y FTP_PASSWORD como secretos del entorno interserver de GitHub. Mantener las claves de Google exclusivamente en private/. Verificar que la ejecución de Actions esté cubierta por la cuota gratuita. Ejecutar Actions → Validar y publicar en InterServer → Run workflow. Sin marcar publish solo verifica. Al marcarlo, valida y sube únicamente los archivos enumerados en deploy/publish.py. Verifica el marcador y cada transferencia. No sincroniza ni borra otras carpetas. Evitar publicar durante una ejecución. Si queda .deploying, el CLI se bloquea hasta repetir la publicación completa. Configurar `FTP_REMOTE_DIR` como variable del entorno. Con una cuenta FTPS cuya raíz es `app/`, usar `/`. Para una cuenta cuya raíz FTP contiene la carpeta CRON, usar `/CRON/mkm-analytics-report/app`. La ruta es relativa a la raíz que ve la cuenta FTPS. El marcador .mkm-target debe existir en el destino antes de publicar.

3. Tras la primera publicación, preparar la configuración una sola vez. El lanzador selecciona un PHP CLI compatible sin cambiar el PHP del sitio. No se requiere Composer. Confirmar en el servidor la salida del diagnóstico, los permisos y la hora.

```sh
cd /home/USUARIO/CRON/mkm-analytics-report
umask 077
test -e private/report.ini || cp app/.env.example private/report.ini
chmod 600 private/report.ini
date
/bin/sh app/run.sh --offline-check
```

4. Usar la cuenta de servicio ya autorizada como Lector de la propiedad. Guardar el JSON y la clave Gemini exclusiva en los archivos privados indicados, modo 600. No crear proyectos adicionales ni vincular facturación. Si se prohíben las claves, detener el despliegue. Dejar vacíos GA4_KEY, GEMINI_KEY_FILE y STATE_DIR para usar las rutas del árbol. MKM_CONFIG permite indicar otro INI privado para pruebas locales.
5. En report.ini establecer GA4_PROPERTY_ID con el identificador de MKM Web, REPORT_TO exclusivamente al Hotmail autorizado en el PRD y MAIL_FROM al remitente confirmado. MAIL_ADAPTER debe apuntar al ejecutable autorizado compatible con sendmail -i -t -f REMITENTE. El programa usa MAIL_FROM como remitente del sobre y del encabezado From, con el nombre MKM Digital Intelligence. Exim puede aplicar su propia política; comprobar en el correo recibido Return-Path, Sender y Authentication-Results (SPF, DKIM y DMARC). Requiere proc_open. Si solo hay SMTP autenticado, detener el envío hasta adaptar el transporte. Comprobar Email Deliverability y Track Delivery.
6. Dejar EVENT_MAP vacío hasta verificar instrumentación. Ejemplo ilustrativo en una línea del INI, `EVENT_MAP={"phone":"llamada_verificada","whatsapp":"@link","form":"envio_confirmado","signup":"alta_confirmada"}`. Cada objetivo usa una fuente. Un evento personalizado sustituye los clics genéricos. Sin mapa, solo se reconocen enlaces tel y dominios WhatsApp observados en click. Los destinos se descartan tras clasificarlos. No deducir leads ni sumar usuarios únicos.
7. Gemini es opcional. Verificar que la clave corresponda al proyecto gratuito, que el modelo siga disponible sin cargo y que haya margen en la cuota horaria. Si hay dudas, mantener GEMINI_FREE_CONFIRMED=no. Si se confirma, indicar GEMINI_MODEL y cambiar el indicador a yes. No hay sustitución de modelo, herramientas ni búsquedas. Revisar el nivel antes de cualquier cambio de facturación y deshabilitar el indicador si cambia. La aplicación no consulta facturación automáticamente.

Gemini identifica dos comparaciones entre las métricas y periodos disponibles. El código verifica el sentido de cada comparación con tolerancia al redondeo, redacta los resultados con los valores de GA4 y recomienda cómo dar seguimiento a las métricas elegidas. La introducción incluye un párrafo fijo sobre las limitaciones. El código conserva el resumen numérico y las tablas verificables. Recibe agregados y categorías cerradas, sin rutas libres, destinos, identificadores ni nombres de ciudades. Si coinciden los datos y las opciones del informe, reutiliza la introducción validada de la vista previa. Una reserva diaria compartida por pruebas y producción permite un análisis, con hasta tres solicitudes en total si Gemini devuelve 503. Los 429 conservan el respaldo inmediato. Si falla, el informe identifica el respaldo. GA4 admite hasta tres intentos por petición ante 429 o 5xx. Si Retry-After supera 30 segundos, abandona esa petición sin adelantar el reintento. Las consultas incompatibles se separan por métrica manteniendo el filtro. Una limitación se indica en el informe.

## Validación previa

```sh
cd /home/USUARIO/CRON/mkm-analytics-report/app
/bin/sh run.sh --check-gemini
/bin/sh run.sh --health-check
/bin/sh run.sh --date=2024-12-04 --dry-run
/bin/sh run.sh --dry-run
/bin/sh run.sh --test-send
```

La comprobación de Gemini consulta el modelo con la clave sin generar contenido. Una vista previa marcada «Análisis con Gemini» confirma también la generación. El diagnóstico general consulta la zona real, valida consultas y comprueba el ejecutable de correo sin enviar. Si devuelve review_queries, revisar los estados, restricciones y compatibilidad antes de continuar. El ensayo guarda preview-FECHA.html, .txt y .json en STATE_DIR y recalcula el historial sin enviar. Comparar con una exploración GA4 de idénticas fechas y ambos hosts exactos. Los datos recientes pueden cambiar. Comprobar totales sin dimensiones, porcentajes, siete días y rutas. Revisar HTML antes del envío de prueba.

El mensaje de prueba llega únicamente al Hotmail indicado en el PRD y lleva (PRUEBA). Confirmar recepción con el propietario, bandeja o spam, autenticación SPF/DKIM/DMARC en encabezados, acentos y lectura en iPhone y Outlook. La aceptación local no demuestra entrega. Repetir el mismo comando para comprobar que se omite. Usar otra fecha para una nueva prueba.

## Programación, recuperación y reversión

Verificar la hora del servidor y la ruta absoluta de PHP. En Cron Jobs, si el proveedor permite intervalos de cinco minutos, usar `*/5 * * * *` y el comando siguiente. El programa solo trabaja durante el minuto 08:00 de Ciudad de México. Si se cambia el minuto, alinear la expresión. Conservar la notificación de errores de cron y revisar el registro diario. No redirigir stderr a /dev/null.

```sh
/bin/sh /home/USUARIO/CRON/mkm-analytics-report/app/run.sh --scheduled --test-send
```

El propietario configura personalmente Cron Jobs. El repositorio no instala ninguna tarea. Hacer esta prueba en una fecha aún no enviada en modo prueba. Retirar la entrada temporal tras verificarla. **Solo tras confirmación del propietario**, cambiar PRODUCTION a yes y usar la misma entrada sin --test-send. Verificar la primera entrega y coordinar la pausa reversible del informe anterior. Para revertir, deshabilitar exclusivamente el nuevo cron, restaurar PRODUCTION=no y reanudar la automatización anterior si se había pausado.

- Si GA4 falla por completo, el proceso sale con error y avisa por stderr para el correo operativo de cron. Revisar permisos Viewer, API, reloj, zona y cuotas. No se emite un informe ficticio. Si el servidor no entrega avisos de cron, supervisar los registros privados.
- Ante busy, comprobar si sigue activo el proceso. No borrar el lock. Si hay datos parciales, revisar reports.data y recalcular con --dry-run. No se reenvía automáticamente.
- deliveries conserva la reserva por propiedad, día, destinatario y modo incluso tras la purga. sending tras una caída y delivery_unknown bloquean reintentos. Buscar Message-ID en el transporte y Hotmail. Si se confirma entrega, reconciliar el estado con respaldo y registro de evidencia. Si se confirma rechazo, solo con autorización explícita y respaldo liberar la reserva exacta en mantenimiento. No existe opción de reenvío forzado.
- Respaldar history.sqlite con el proceso detenido y conservar permisos privados. Restaurar siempre el registro de entregas antes de reactivar. Los datos y vistas previas se purgan a los 365 días y los registros diarios a los 30 por defecto. La limpieza ocurre al ejecutar. Las reservas mínimas permanecen para impedir duplicados históricos.


## Pruebas y revisión local

Ejecutar `bash tests/check.sh` desde la raíz Git. Comprueba exclusiones, sintaxis PHP, integración con respuestas simuladas, bloqueo, autenticación firmada y despliegue simulado. Revisar también `git diff --cached` antes de publicar. La prueba de correo captura bytes en un archivo temporal sin usar un servidor real.

En macOS se puede ejecutar `mkdir -p var && php tests/run.php var && swift tests/layout.swift var/ejemplo.html var/mobile.png` para validar ocho secciones a tres anchos. Los archivos de ejemplo son sintéticos. Las vistas previas reales se mantienen fuera de Git.
