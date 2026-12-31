# 08 — Servidor: VM de la intranet y entorno de desarrollo

**SPUI — Sistema de Pantallas Informativas Universitarias (UNRaf)**

La instalación de la Raspberry Pi está en `09_instalacion_raspberry.md`; la carga de datos, en `07_manual_uso_cms.md`.

---

## 1. La VM de la intranet frente a lo que pide SPUI

SPUI va a la VM donde ya corren las apps de la intranet. **La fecha todavía no está definida:** esta sección compara, no instala nada. Relevado el 04/11/2026 y de nuevo el 04/12/2026, por línea de comando y sólo con consultas. Es Debian 12.15 sobre VMware, y Apache atiende PHP por **PHP-FPM**: los valores de abajo son los de `/etc/php/8.4/fpm/`, no los de consola.

| Requisito | En la VM | Estado |
|---|---|---|
| PHP 8.2 o superior (Symfony 7.4) | 8.4.27, del repositorio `packages.sury.org` | ✅ |
| `pdo_mysql`, `gd`, `curl`, `fileinfo`, `sockets`, `zip` | Están | ✅ |
| **`intl`** | No está | ❌ **Rompe la vista previa del TV:** `PantallaTvService::fechaLegible()` usa `IntlDateFormatter('es_AR', …)`, y sin la extensión el polyfill de Symfony sólo acepta `en` y lanza una excepción. **Decisión de Mateo (04/11/2026): el código sigue usando `intl`; se instala en la VM** |
| `mbstring` | No está | 🟡 El polyfill de Symfony la reemplaza; conviene instalarla |
| Subida de archivos: hasta 200 MB (`MediaStorageService::TAMANIO_MAXIMO`) | `upload_max_filesize` 20M, `post_max_size` 20M | ❌ El CMS toma el menor: **menos de 20 MB por archivo**. Un video institucional no entra. `post_max_size` tiene que ser mayor que `upload_max_filesize` |
| Memoria por pedido | `memory_limit` 128M | 🟡 Los videos ya se entregan de a partes, sin cargarlos en memoria (04/11/2026). Queda `ImagenNormalizerService`, que necesita unos 5 bytes por píxel: una foto de 50 megapíxeles no entra. Conviene subir el límite a 256M |
| CPU y memoria | 2 núcleos; 3,8 GB, 2,2 GB disponibles (04/12) | 🟡 Compartidos con las otras apps. Las pruebas de carga se midieron en una PC de 8 núcleos y 15,7 GB: **no se pueden trasladar**, hay que repetirlas acá |
| Disco | 61 GB, 26 GB libres (56 %) el 04/12; el 04/11 eran 5,4 GB | ✅ Los medios van a S3, así que SPUI ocupa poco |
| Zona horaria | Sistema y `date.timezone` de FPM en `America/Argentina/Buenos_Aires`, con NTP (04/12) | ✅ `TimezoneSubscriber` la fija igual |
| MySQL | 8.0.21, la misma versión que declara `doctrine.yaml` | ✅ Falta crear el schema `spui` |
| Configuración de MySQL | `World-writable config file … is ignored` en `conf.d/mysql.cnf` y `mysql.conf.d/mysqld.cnf` | ⚠️ **No es de SPUI y afecta a toda la intranet:** MySQL ignora esos dos archivos porque cualquier usuario puede escribirlos. Corregir los permisos (644) hace que empiecen a aplicarse en el próximo reinicio, así que hay que revisarlos antes |
| Apache con HTTPS | 2.4.68; certificado de Let's Encrypt para el dominio de la intranet; el 80 redirige al 443 | ✅ |
| Certificado para Mosquitto (8883) | El de Apache sirve. Se renueva con **certbot** (`certbot.timer` activo) y `renewal-hooks/deploy/` está vacía (15/12/2026) | ✅ El *deploy hook* del §3, paso 3, sirve tal cual y no pisa nada existente |
| Módulos de Apache para el WebSocket del navegador | Hay `proxy`, `proxy_fcgi`, `rewrite`, `headers` y `ssl`; **faltan `proxy_http` y `proxy_wstunnel`** | ❌ Hacen falta para la ruta `/spui-mqtt` (§3, paso 4) |
| Procesos de PHP-FPM | `pm = dynamic`, `pm.max_children = 32`, 1–3 de reserva | ✅ Medido en la VM local con el mismo valor (04/12, `docs/pruebas/2026-12-04_analisis.md`): en la ráfaga de 100, PHP no pasó de 346 MB y la VM de 27,7 % de RAM. Los 5,7 GB de antes eran de la PC en modo `dev`. 32 alcanza y no hay que tocarlo |
| Cortafuegos (ufw) | Abiertos 22, 80 y 443 a todos; 3306 sólo al equipo de respaldo | ❌ Falta abrir el 8883 a las Pi |
| Quién compila los assets | Sin relevar. `public/assets` es de toda la intranet | ❓ **Consultar antes del primer despliegue:** qué usuario corre `asset-map:compile` y cómo están los permisos de `public/assets` (dueño y ACL). En la VM de ensayo, compilar con un usuario distinto del que escribe después dejó archivos sin escritura (`11_mantenimiento.md` §1.1, 15/12/2026) |
| Mosquitto 2.x con Dynamic Security | Inactivo o sin instalar; sin 1883, 8883 ni 9001 | ❌ Hay que instalarlo |
| Daemon `spui:mqtt:subscribe` como servicio | No está | ❌ `config/servicios/instalar-servicio.sh` |

**El certificado, sin `sudo` y sin cambiar nada** (relevado el 15/12/2026; se repite si cambia la VM). La primera consulta muestra quién lo emitió y cuándo vence; la segunda, si certbot tiene su renovación programada; la tercera, si ya hay acciones que corren después de cada renovación:

```bash
openssl s_client -connect intranet.unraf.edu.ar:443 -servername intranet.unraf.edu.ar </dev/null 2>/dev/null | openssl x509 -noout -issuer -dates
systemctl list-timers 2>/dev/null | grep -i -E 'certbot|acme'
ls /etc/letsencrypt/renewal-hooks/deploy/ 2>&1
```

- `issuer` con `Let's Encrypt` y un `certbot.timer` listado: se renueva con certbot, y el paso 3 sirve tal cual.
- Sin timer de certbot: lo renueva otra herramienta (`acme.sh`, un cron propio). Preguntar cuál antes del paso 3, porque cambia dónde se engancha la copia para Mosquitto.
- `Permission denied` en el `ls`: es normal sin `sudo`. Alcanza con las dos primeras.

### 1.1. Cómo está montada la intranet en la VM (04/12/2026)

- **No es como en desarrollo.** El `DocumentRoot` es `/var/www/html`, no el `public/` del monorepo. Ahí conviven varias apps Symfony sueltas, cada una con su `bin/console`, y el monorepo es la carpeta `Intranet/`, que tiene `.git`. La intranet se sirve bajo **`/Intranet/public/`**: `Intranet/index.php` redirige ahí y el `.htaccess` de `public/` pasa todo al front controller. El CMS de SPUI queda en `https://intranet.unraf.edu.ar/Intranet/public/spui` y la API en `.../Intranet/public/api/spui`, que es el `SPUI_API_URL` de las Pi.
- **SPUI todavía no está en el monorepo de producción.** `Intranet/apps/` tiene contratos, frontend, portallaburo, sgp, sistemasat, TestApp y viaticos.
- **`/var/www/html/spui` es otro proyecto**, un SPUI anterior y obsoleto (Symfony suelto de 2023–2025, dueño `root`), reemplazado por este. Ocupa la URL `/spui/` y no choca con `/Intranet/public/spui`. No se tiene en cuenta (Mateo, 04/12/2026).
- **Las tareas de la intranet** se programan en el cron del sistema con `APP_ID=<app> php bin/console …`, como el aviso semanal de viáticos.
- **Configuración propia de la UNRaf** en Apache:
  - `unraf-headers.conf`: `nosniff`, `X-Frame-Options SAMEORIGIN`, HSTS de un día y sin `X-Powered-By`.
  - `unraf-deny-sensibles.conf`: niega `.git`, carpetas `config`, `.env`, `.yml` y `composer.*`.
  - `unraf-seguridad.conf`.
  - No hay CSP, así que Bootstrap y SortableJS por CDN no se bloquean.
- **En PHP** está `99-unraf.ini` (`expose_php = Off`).
- **El vhost del 80** manda los `.php` a `php7.4-fpm.sock`, que ya no existe. Sólo importa si se entra por HTTP sin el dominio, por ejemplo por IP. Las Pi tienen que usar **`https://` con el dominio**.
- **También corren** fail2ban y el agente de Wazuh. Un `rsync` semanal copia `/var/www/html` a otro equipo.

## 2. Lo que falta relevar

**Descargas:** cada descarga ocupa un proceso de PHP mientras dura, y el tráfico pasa por la VM. Con pocos procesos, un video nuevo que muchas pantallas bajen a la vez puede demorar al resto de las apps: por eso importa `pm.max_children`. Si hiciera falta, la mejora es que la Pi baje directo de S3, y eso exige cambiar el cliente y el cortafuegos del §9.9 del Informe.

También hace falta saber si la VM tiene salida hacia el bucket S3 y si las Pi del piloto llegan al 443 y al 8883. Para el S3, el primer comando muestra sólo la dirección y el puerto, sin las claves; el segundo imprime un código: cualquiera, incluso 403, significa que llega, y `000` que no llega o que ese S3 no usa HTTPS (probar con `http://`):

```bash
grep -E 'S3_ENDPOINT|S3_PORT' <carpeta_de_la_intranet>/.env.local.php
curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 https://<direccion>:<puerto>/
```

**Relevado el 15/12/2026:** la VM llega al S3 (`200` contra el servicio de ARSAT por HTTPS). Los medios de SPUI pueden ir al mismo bucket que viáticos.

**La hora (NTP).** Con HTTPS, una Pi con el reloj muy atrasado sólo se recupera por NTP (`06` §5, R1 del 04/12/2026). Hay que saber si en la red de la UNRaf se puede salir a NTP y si hay un servidor de hora interno. Se averigua desde la VM, sin `sudo` y sin cambiar nada:

```bash
# 1. Con qué servidor se sincroniza la VM y si lo logró
timedatectl
timedatectl timesync-status 2>/dev/null || chronyc sources 2>/dev/null

# 2. Si sale a NTP público: una consulta de hora a pool.ntp.org (UDP 123), lo mismo que hace cualquier equipo al arrancar
python3 -c 'import socket,struct,time;s=socket.socket(socket.AF_INET,socket.SOCK_DGRAM);s.settimeout(5);s.sendto(b"\x1b"+47*b"\0",("pool.ntp.org",123));d=s.recv(48);print("NTP publico OK:",time.ctime(struct.unpack("!I",d[40:44])[0]-2208988800))'
```

Cómo se lee:
- **Paso 1 con `System clock synchronized: yes` y un servidor público** (como `*.pool.ntp.org`): la red ya deja salir a NTP, el paso 2 no hace falta.
- **Paso 1 con `System clock synchronized: yes` y un servidor interno** (una IP privada o un nombre de la UNRaf): ese es el servidor de hora que se le configura a la Pi. No hay que instalar nada.
- **Paso 2 con `NTP publico OK`:** la red deja salir a NTP, y la Pi se corrige sola con su configuración de fábrica.
- **Paso 2 con `timed out`:** no hay salida a NTP público. Queda el servidor interno del paso 1, o instalar `chrony` en la VM.

La VM no está en la misma red que las Pi del campus. Si da bien, igual se confirma con la primera Pi del piloto: `timedatectl` tiene que decir `synchronized: yes`.

**Las redes del campus, relevadas el 09/12/2026 con una notebook:**

| Red | Clave fija, sin portal | Llega a `intranet.unraf.edu.ar:443` | NTP |
|---|---|---|---|
| UNRaf | ✅ | ✅ | ✅ |
| UNRaf_Libre | ✅ | ✅ | ✅ |
| UNRaf_Reservado | ✅ | ✅ | ✅ (un servidor del pool no respondió; otros tres sí) |
| UNRaf_Docentes | Sin datos | — | — |

- **Desde adentro, el nombre de la intranet resuelve a su IP pública:** las Pi van a salir y volver a entrar por el equipo de borde. Para el 8883 hay que abrirlo ahí (reenvío a la VM) además de en ufw, y la VM probablemente vea la IP del equipo de borde y no la de cada Pi. Alternativa a consultar: que las Pi resuelvan el nombre a la IP interna de la VM (una línea en su `/etc/hosts`), y el certificado sirve igual.
- **Cable:** es lo preferido (guía 09 §1). Consultar si hay un punto de red cerca de cada pantalla.
- **Las IP de las Pi** las da el DHCP y pueden cambiar. A SPUI no le afecta (busca al servidor por nombre), pero para entrar por SSH hace falta saberlas: pedir una reserva por MAC, o que la Pi informe su IP en la telemetría (cambio chico, sin hacer).

**Relevado el 09/12/2026:** la VM se sincroniza con un servidor público (`2.debian.pool.ntp.org`), con `systemd-timesyncd`: `System clock synchronized: yes`, 2,4 ms de demora. **La red de la UNRaf deja salir a NTP:** las Pi usan su configuración de fábrica, sin servidor interno. Falta sólo confirmarlo con la primera Pi en la red de las pantallas.

## 3. Pasos para la migración, cuando se defina la fecha

**Antes de todo: el `composer.lock` del monorepo.** Desde el 10/09/2026, el de `main` y `backupMain` en GitLab no es un JSON válido: un merge dejó bloques duplicados. El de `backupMain` lo regeneró el mantenedor del monorepo (`dca6308fc`). El de `main` sigue roto, pero `main` va a cambiar mucho por motivos ajenos a SPUI: no se apura. SPUI se integra sobre la rama que corre producción.

### 3.0. Lo que una app nueva necesita en el monorepo (lo que hizo `spui-integracion`)

El ensayo del 03–04/12 lo armó en la rama local `spui-integracion` (commit `975505008`, sobre `backupMain` `dca6308fc`), que **no se sube**: sirve de referencia para comprobar que producción tenga lo mismo cuando se despliegue. Son dos partes: lo que va en archivos del monorepo y lo que se hace en el servidor.

**En archivos del monorepo (versionados):**

| Archivo | Qué se agrega | Para qué | Si falta |
|---|---|---|---|
| `composer.json` | `endroid/qr-code ^6.1`, `php-mqtt/client ^2.3`, `symfony/rate-limiter 7.4.*`; `"SPUI\\": "apps/spui/src"` en `autoload` **y** en `autoload-dev` | Las librerías de SPUI y que Composer encuentre su código | La app no arranca: clases inexistentes |
| `composer.lock` | Sólo esos paquetes nuevos (`composer require`, sin actualizar los demás) | Que `composer install` instale exactamente eso | Ídem |
| `config/packages/doctrine.yaml` | La conexión `spui` (`'%env(resolve:DATABASE_BASE_URL)%/spui'`, la misma forma que `sat` y `sgp`) y el entity manager `SPUI` (entidades en `apps/spui/src/Entity`) | La base propia de SPUI | Error de Doctrine al arrancar |
| `config/packages/security.yaml` | Las reglas de `^/api/spui` **antes** del catch-all `^/spui`: públicas `reproductores/(sync\|heartbeat\|telemetria\|eventos)` (`eventos`: el Historial de cada Pi, desde el 16/12/2026), `media/` y `qr/{id}/(r\|imagen)`; el resto con `ROLE_SPUI` o `ROLE_SUPERADMIN` | Las Pi entran con su API key, no con sesión; el resto de la API es administración | **`^/spui` no cubre `/api/spui`: sin estas reglas la API queda abierta, o las Pi reciben el login de Google** |
| `config/packages/asset_mapper.yaml` | `apps/spui/assets/` en `paths` | Los JS y CSS del panel | El panel sin estilos |
| `importmap.php` | La entrada `spuiMap` (`apps/spui/assets/spuiMap.js`, `entrypoint: true`) | Ídem | `asset-map:compile` falla |
| `.env` | `spui` en `APP_NAMES` y los defaults vacíos de `MQTT_*` y `SPUI_MQTT_SALT` | Checkout limpio y documentación de las variables | — (en producción manda `.env.local.php`) |

**En el servidor (no versionado):**

| Qué | Detalle |
|---|---|
| El código de la app | Clonar el repositorio de SPUI en `apps/spui` (en GitLab, la versión final apta para despliegue) |
| `vendor/` | `composer install` en la raíz, con el `composer.lock` de arriba |
| `.env.local.php` | **`spui` en `APP_NAMES`, primero en la lista:** producción elige la app por el primer nombre que aparece en la URL, y una URL de SPUI (un archivo, una búsqueda) puede contener el nombre de otra app. Además `MQTT_HOST/PORT/USER/PASS`, `MQTT_ADMIN_USER/PASS`, `SPUI_MQTT_SALT`, `SPUI_CORS_ORIGINS` con el dominio, y si cambian, `SPUI_STORAGE_DRIVER` y `SPUI_TIMEZONE`. `DATABASE_BASE_URL` y las de S3 ya existen |
| La base | Schema `spui` con la convención de la intranet, sin migraciones desde cero (paso 2) |
| Caché y assets | `php bin/console cache:clear --id=spui` y `php bin/console asset-map:compile --id=spui` |
| Permisos de usuario | Asignarle `ROLE_SPUI` a quien opere el panel, desde la administración de roles de la intranet |
| Broker y servicio | Pasos 3 a 5 |

**Quién hace cada cosa.** El sistema de la VM lo administra Infraestructura; las apps del monorepo, su mantenedor; SPUI, Mateo. Lo que toca algo compartido se acuerda o lo hace Infraestructura: los paquetes con `apt` y `php.ini` (paso 1, afecta a todas las apps), la instalación de Mosquitto y el *deploy hook* del certificado (paso 3), los módulos y el vhost de Apache, ufw y el equipo de borde (paso 4). Lo propio de SPUI (código, `.env.local.php`, la base, el servicio, caché y assets) lo hace Mateo.

1. **PHP:** `sudo apt install php8.4-intl php8.4-mbstring`; subir `upload_max_filesize` a 200M y `post_max_size` por encima de eso en `/etc/php/8.4/fpm/php.ini`; reiniciar con `sudo systemctl restart php8.4-fpm`. Afecta a todas las apps de la VM: acordarlo antes.
2. **Base:** crear el schema `spui`, vacío. **No correr las migraciones desde cero:** las de julio de 2026 se escribieron sobre la base de desarrollo tal como estaba y no se pueden encadenar en una base nueva. `Version20260702140456` vuelve a crear `FK_8C0CB1A5E7089003`, que ya creó `Version20260702133532`, y falla con el error 1826 (pasó en la VM local el 04/12/2026). En una base nueva se crea el esquema desde las entidades y se marcan todas las migraciones como hechas:
   `php bin/console doctrine:schema:create --id=spui --em=SPUI`, `php bin/console doctrine:migrations:sync-metadata-storage --id=spui` (crea `migration_versions`) y `php bin/console doctrine:migrations:version --add --all --id=spui -n`.
   El resultado es el mismo: la base de desarrollo, migración por migración, coincide con las entidades (`doctrine:schema:validate`). Las migraciones con datos sólo transforman filas que ya existían, así que en una base vacía no hacen nada. Las que vengan después se aplican con `doctrine:migrations:migrate`, como siempre.
3. **Mosquitto:** instalarlo y adaptar `config/mosquitto/mosquitto.conf`, que hoy tiene rutas de Windows (certificados y plugin). **El certificado del 8883 es el de Let's Encrypt de la intranet**, el mismo de Apache, no uno propio: así la Pi lo valida con las CA del sistema (`MQTT_CA_CERT` vacío), como en la VM de ensayo. `generar-certificados.ps1` queda sólo para desarrollo.
   - **Por qué una copia:** la clave privada de `/etc/letsencrypt/live/` sólo la lee root, y Mosquitto corre como `mosquitto`. Se copia a `/etc/mosquitto/certs/` con ese dueño, y en `mosquitto.conf` el listener 8883 lleva `certfile /etc/mosquitto/certs/fullchain.pem` y `keyfile /etc/mosquitto/certs/privkey.pem`, sin `cafile`.
   - **La renovación:** Let's Encrypt vence a los 90 días y certbot lo renueva solo, pero sólo para Apache. Sin otra acción, Mosquitto sigue con la copia vieja y cuando vence **las Pi rechazan la conexión al broker**: se pierden las alertas instantáneas y la telemetría, y el panel las muestra desconectadas, aunque el contenido sigue actualizándose por HTTPS. Para que no pase, un *deploy hook* de certbot rehace la copia y reinicia Mosquitto después de cada renovación; las Pi se reconectan solas en unos segundos. Con certbot (si se renueva con otra herramienta, ver §1):

     ```bash
     sudo tee /etc/letsencrypt/renewal-hooks/deploy/spui-mosquitto.sh >/dev/null <<'EOF'
     #!/bin/sh
     # SPUI: copia el certificado renovado para Mosquitto y lo reinicia.
     set -e
     DOMINIO=intranet.unraf.edu.ar
     # certbot avisa qué dominios renovó; a mano (sin la variable) copia siempre
     if [ -n "$RENEWED_DOMAINS" ]; then
       case " $RENEWED_DOMAINS " in *" $DOMINIO "*) ;; *) exit 0 ;; esac
     fi
     install -d -o mosquitto -g mosquitto -m 750 /etc/mosquitto/certs
     install -o mosquitto -g mosquitto -m 640 /etc/letsencrypt/live/$DOMINIO/fullchain.pem /etc/mosquitto/certs/fullchain.pem
     install -o mosquitto -g mosquitto -m 600 /etc/letsencrypt/live/$DOMINIO/privkey.pem   /etc/mosquitto/certs/privkey.pem
     systemctl restart mosquitto
     EOF
     sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/spui-mosquitto.sh
     sudo /etc/letsencrypt/renewal-hooks/deploy/spui-mosquitto.sh   # la primera copia, a mano
     ```

     Se comprueba con `openssl s_client -connect intranet.unraf.edu.ar:8883 -servername intranet.unraf.edu.ar </dev/null 2>/dev/null | openssl x509 -noout -enddate`, que tiene que dar la misma fecha que el 443. Cómo revisarlo después: `11_mantenimiento.md` §2.
   - **Los reproductores que ya existían no se recrean solos en un broker nuevo:** el CMS les rehace el rol en cada sync, pero no el usuario, porque sólo guarda el hash de la API key. Hay dos formas: regenerar la clave desde la ficha del reproductor y actualizar el `spui.env` de cada Pi, o crear el usuario `spui-repro-{id}` con la contraseña que la Pi ya usa, `sha256(api_key + SPUI_MQTT_SALT)`. La segunda es la que se usó en la VM local, y no obliga a tocar la clave. En Mosquitto 2.0.11 (Debian 12), el listener WebSocket ignora la dirección `127.0.0.1` y escucha en todas las interfaces. No queda expuesto porque ufw no abre el 9001. Comprobarlo con `ss -tlnp`.
4. **Puertos:** 1883 sólo en `127.0.0.1`; 8883 abierto únicamente a las Pi; 9001 sólo en `127.0.0.1`, sin abrirlo al firewall.
   - **El 8883 se abre en el servidor, no en la Pi** (la Pi endurecida ya deja salir hacia el servidor por 80, 443 y 8883, `09` §18). Dentro del campus el dominio resuelve a la IP pública (§2), así que hay dos caminos, a elegir con Infraestructura:
     - **Reenvío en el equipo de borde:** el 8883 de la IP pública hacia la VM, más la regla en ufw. La VM va a ver llegar las conexiones desde el equipo de borde, así que la regla de ufw no puede filtrar por la IP de cada Pi.
     - **Resolver el nombre a la IP interna en cada Pi:** una línea `<ip_interna_de_la_vm> intranet.unraf.edu.ar` en su `/etc/hosts` (`09` §11.1). No se toca el equipo de borde, ufw abre el 8883 sólo a la red de las Pi y el certificado sirve igual porque el nombre es el mismo. Si la IP interna de la VM cambia, hay que corregir cada Pi.
   - Sin el 8883 las Pi siguen mostrando contenido por HTTPS, pero sin alertas instantáneas ni telemetría, y el panel las ve conectadas sólo por el heartbeat.
   - **El WebSocket del navegador:** por HTTPS, el navegador entra con `wss://` por el puerto del sitio (ruta `/Intranet/public/spui-mqtt`: el prefijo de la intranet más `MqttSecurityService::RUTA_WEBSOCKET`), así que Apache necesita `proxy_wstunnel` y una regla de esa ruta hacia `ws://127.0.0.1:9001` (`config/mosquitto/README.md`).
5. **Servicio:** `config/servicios/instalar-servicio.sh`. Un solo servicio cubre telemetría, mantenimiento y rollup.
6. **Entorno:** en la configuración de la VM, `SPUI_MQTT_SALT` (idéntico al de cada Pi), `MQTT_*`, `SPUI_CORS_ORIGINS` con el dominio real y `SPUI_URL_PUBLICA=https://intranet.unraf.edu.ar/Intranet/public` (los enlaces de los correos). El correo de avisos (`SPUI_CORREO_ACTIVO=1`) se enciende recién cuando Mateo lo decida: `11` §1.2. Compilar los assets con `php bin/console asset-map:compile --id=spui`.
7. **Pi:** apuntar `SPUI_API_URL` y `MQTT_HOST` al servidor nuevo y repetir §5.
8. **Pruebas:** repetir CP11 y CP12 en la VM (`10_pruebas.md` §1.1).

Lo que viene después de instalar (actualizar SPUI, revisar el certificado, parches de las Pi, respaldo) está en **`11_mantenimiento.md`**, con una bitácora donde se anota cada intervención.

## 4. Entorno de desarrollo

Hoy el CMS corre en la PC con WampServer. Apache escucha en el 80 y Mosquitto se instala como servicio de Windows.

```
listener 1883 127.0.0.1     sin TLS, sólo local
listener 8883 0.0.0.0       TLS, lo que usan el CMS y las Pi
listener 9001 0.0.0.0       WebSocket, para el navegador
allow_anonymous false       usuarios y permisos con Dynamic Security
```

⚠️ **La copia de la configuración en el directorio de instalación se pierde al reinstalar Mosquitto.** Ya pasó dos veces. Si dejan de andar las alertas o la telemetría después de reinstalar algo, empezar por `config/mosquitto/README.md`, *Recuperación ante reinstalación de Mosquitto*.

**La IP del host cambia por DHCP.** El reproductor usa el nombre `intranet` de su `/etc/hosts`, y si la dirección cambia deja de sincronizar: se corrige esa línea. En producción corresponde un nombre DNS real.

**Abrirle el paso a una Pi** (placeholders en `README.md` §4). En `httpd-vhosts.conf`, bloque `<Directory "c:/wamp64/www/intranet/public/">`, agregar `Require ip <ip_de_la_pi>` y reiniciar los servicios de WAMP. Ese bloque lo comparten todas las apps: va la IP exacta, nunca la subred. Y en PowerShell como administrador:

```powershell
netsh advfirewall firewall add rule name="SPUI - Apache desde Pi" dir=in action=allow protocol=TCP localport=80 remoteip=<ip_de_la_pi>
netsh advfirewall firewall add rule name="SPUI - Mosquitto desde Pi" dir=in action=allow protocol=TCP localport=8883 remoteip=<ip_de_la_pi>
```

`config/servicios/abrir-firewall-desarrollo.ps1` es otra cosa: abre el 80 a toda la subred para probar QR desde un celular. Se quita con `-Quitar` al terminar.

**Comprobar** desde la Pi con `curl -i -X POST http://<ip_del_host>/api/spui/reproductores/sync`. Tiene que dar **401**. Un timeout es firewall o Apache; un 403 es que falta `Require ip`.

**Daemon de telemetría** (PowerShell como administrador, requiere NSSM):

```powershell
cd c:\wamp64\www\intranet\apps\spui\config\servicios
.\instalar-servicio-telemetria.ps1
```

Sin este proceso la telemetría no llega a la base, y tampoco corren el mantenimiento ni el rollup, que viven dentro de él.

### 4.1. VM local de ensayo (diciembre 2026)

Una VM de Hyper-V en la PC de desarrollo, `spui-vm`, armada igual que la de la intranet (Debian 12, 2 núcleos, 4 GB, `/var/www/html/Intranet`, SPUI bajo `/Intranet/public/`). Se usa para ensayar la migración y para medir CP11 y CP12 con recursos parecidos a los reales.

- **Actualizar su código:** `11_mantenimiento.md` §1.1, con un `git bundle` porque la VM no tiene remoto.

- **Nombre y certificado:** entra a la tailnet como `<nombre_vm>.<tailnet>.ts.net`, con certificado de Let's Encrypt (`tailscale cert`, vence a los 90 días). Lo usan Apache y Mosquitto (8883), y la Pi valida los dos con las CA del sistema (`MQTT_CA_CERT` vacío).
- **Entrar al panel:** `ssh <usuario>@<vm> "sudo -u www-data php /var/www/html/Intranet/apps/spui/tools/verificacion/sesion.php"` y el código va en la cookie `PHPSESSID`.
- **Simulador contra la VM**, desde la PC: `simulador.py <escenario> --ssh <usuario>@<vm> --mqtt-ca sistema --api https://<nombre_vm>.<tailnet>.ts.net/Intranet/public/api/spui --mqtt-host <nombre_vm>.<tailnet>.ts.net`. `sim.php`, la sesión de prueba y la medición de CPU y RAM corren en la VM por SSH, con clave. La sesión necesita una regla de sudoers, sólo en la VM:

  ```bash
  echo "<usuario> ALL=(www-data) NOPASSWD: /usr/bin/php /var/www/html/Intranet/apps/spui/tools/verificacion/sesion.php" | sudo tee /etc/sudoers.d/spui-sesion
  sudo chmod 440 /etc/sudoers.d/spui-sesion && sudo visudo -c
  ```

## 5. Cómo saber que funciona

| # | Qué probar | Qué tiene que pasar |
|---|---|---|
| 1 | `curl` con la API key al `/sync` desde la Pi | JSON con `pantallas[]` |
| 2 | `journalctl -u spui -f` | `Sync OK`, prefetch de archivos y reproducción |
| 3 | Pantalla conectada a la Pi | Contenido a pantalla completa |
| 4 | Dashboard del CMS | El reproductor pasa a **Conectado** |
| 5 | Activar una alerta desde `/spui/alertas` | Aparece en el log de la Pi casi al instante |
| 6 | `/spui/reproductores/{id}/telemetria` | Los gráficos se llenan |
| 7 | Energía con la hora de apagado ya pasada | El log dice `Fuera de horario: pantalla apagada` |
| 8 | Cortar la red de la Pi | Sigue con la caché y, al volver, sincroniza sola |

## 6. Antes de una demo o de la defensa

Lo que está bien para desarrollo y no para mostrar en serio:

| Tema | Qué hacer |
|---|---|
| HTTP sin cifrar en el CMS y la API | HTTPS en la VM (§3) |
| CORS abierto | `SPUI_CORS_ORIGINS` con los dominios reales |
| IP del host por DHCP | Nombre DNS en la VM |
| Hardening de la Pi | `README.md` §6 |
