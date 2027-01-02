# 11 — Mantenimiento: procedimientos y bitácora

**SPUI — Sistema de Pantallas Informativas Universitarias (UNRaf)**

Qué hacer con SPUI **después de instalado**, en producción y en las Pi. La instalación del servidor está en `08_pendientes_vm.md` §3; la de la Pi, en `09_instalacion_raspberry.md`. Acá van los procedimientos que se repiten y, al final, la **bitácora**: cada intervención se anota ahí, con fecha y resultado.

**Regla:** si se hace algo nuevo de operación (un arreglo, un cambio de configuración, un paso que no estaba), se escribe acá en el momento, como procedimiento si se va a repetir y siempre en la bitácora. Placeholders según `README.md` §4; `<intranet>` es la carpeta del monorepo en la VM (`/var/www/html/Intranet`).

---

## 1. Actualizar SPUI en producción

**Cuándo:** cada vez que haya una versión nueva en el repositorio (GitLab, cuando exista; mientras tanto, el que corresponda). Fuera del horario de más uso: las Pi siguen mostrando lo que tienen en caché mientras dura.

**Antes:** anotar el commit actual, que es al que se vuelve si algo sale mal, y respaldar la base (§8).

```bash
cd <intranet>/apps/spui
git log -1 --format='%h %s'          # anotarlo en la bitácora
stat -c %U .                          # dueño de la carpeta: git se corre con ese usuario
```

**Los pasos:**

```bash
cd <intranet>/apps/spui
git pull                                                   # con el usuario dueño de la carpeta
cd <intranet>
git diff --quiet HEAD@{1} -- composer.lock || composer install --no-dev --optimize-autoloader   # sólo si cambió el lock del monorepo
sudo -u www-data php bin/console doctrine:migrations:migrate --id=spui -n
sudo -u www-data php bin/console cache:clear --id=spui
sudo -u www-data php bin/console asset-map:compile --id=spui
sudo systemctl restart spui-telemetria
```

- `composer install` va sólo si la versión nueva necesita una librería más. SPUI no tiene `composer.json` propio: es el del monorepo, y lo coordina su mantenedor.
- `cache:clear` y `asset-map:compile` como `www-data`, que es quien después escribe en `var/cache`. Si se corren con otro usuario, la caché queda con un dueño que PHP-FPM no puede pisar.
- **Si la versión nueva necesita algo del monorepo, `git pull` en `apps/spui` no lo trae:** es otro repositorio. Hoy: desde el Historial (16/12/2026), `config/packages/security.yaml` de la raíz tiene que tener `eventos` en la regla pública de la API (`^/api/spui/reproductores/(sync|heartbeat|telemetria|eventos)$`, ver `08` §3.0). Sin eso, las Pi no pueden mandar su Historial: lo guardan (hasta 5000 eventos) y lo mandan cuando se corrija. Se comprueba con `curl -s -o /dev/null -w '%{http_code}\n' -X POST https://intranet.unraf.edu.ar/Intranet/public/api/spui/reproductores/eventos`: tiene que dar `401`, no `302`.
- **Variables opcionales** (en `.env.local.php`, después `cache:clear` y reiniciar `spui-telemetria`): `SPUI_HISTORIAL_DIAS`, cuántos días se guarda el Historial de cada reproductor (90 por defecto; 0 = no se borra nunca).
- **El reinicio de `spui-telemetria` no se puede saltear:** es un proceso que dura días, y sigue con el código viejo hasta que se reinicia.

**Cómo saber que salió bien:**

| Qué | Cómo | Esperado |
|---|---|---|
| La API responde | `curl -s -o /dev/null -w '%{http_code}\n' -X POST https://intranet.unraf.edu.ar/Intranet/public/api/spui/reproductores/sync` | `401` (sin clave) |
| El servicio arrancó | `systemctl status spui-telemetria` y `journalctl -u spui-telemetria -n 30` | `active (running)`, sin excepciones |
| Las Pi siguen | Dashboard del panel | Todas **Conectado** en uno o dos minutos |
| El panel | Entrar a Contenidos y a Alertas | Sin errores, con estilos |

**Vuelta atrás:** `git checkout <commit_anotado>` en `apps/spui` y repetir los pasos. Si la versión nueva traía una migración, antes de volver el código hay que deshacerla: `sudo -u www-data php bin/console doctrine:migrations:migrate prev --id=spui`. Si no hay forma, se restaura el respaldo de la base del §8.

### 1.1. VM de ensayo (`spui-vm`): con un `git bundle`, sin remoto

La VM de ensayo (`08_pendientes_vm.md` §4.1) no tiene de dónde hacer `git pull`: los commits de la rama de trabajo están sólo en la PC de desarrollo, sin subir a GitHub. Se llevan en un **`git bundle`**, un archivo con los commits que el repo de la VM lee como si fuera un remoto. Lo demás es igual que en §1.

**Con el script (lo normal, desde el 22/12/2026):** doble clic en `tools\despliegue\Llevar a la VM.cmd`, o `.\tools\despliegue\llevar-a-vm.ps1` desde PowerShell en `apps\spui`.

- **La primera vez** pregunta la VM, su usuario, la carpeta del monorepo y la Pi (Enter deja el valor sugerido). Se guardan en `%LOCALAPPDATA%\spui\llevar-a-vm.json`, fuera del repo; `-Configurar` los vuelve a preguntar.
- **Cada vez** pregunta la rama (Enter: la abierta) y avisa si hay cambios sin commitear, que no viajan. Pide la contraseña de la VM dos veces (una para copiar y otra para entrar; con una llave SSH, ninguna) y la de `sudo` una.
- **En la VM hace estos mismos pasos de abajo** (`tools/despliegue/desplegar-vm.sh`) y decide lo que antes se decidía a mano:
  - frena si `git status` no sale vacío o si `merge --ff-only` se niega;
  - corre las migraciones (si no hay nuevas, no hace nada) y dice cuáles;
  - reinicia `spui-telemetria` sólo si cambió `src/`, `config/` o `migrations/`;
  - si `asset-map:compile` da `Permission denied`, ofrece el arreglo de la ACL de abajo.
- **Avisa lo que no viaja con la app:** compara las líneas de SPUI de `security.yaml`, `asset_mapper.yaml` e `importmap.php` del monorepo con las de la PC (las comillas simples y dobles cuentan igual; `doctrine.yaml` no se compara, porque la VM arma la conexión con sus propias variables), y prueba que `sync` y `eventos` contesten `401` sin clave. Un aviso ahí se corrige a mano (§1).
- **Al final, un Resumen** (paso, resultado y detalle, con el commit de la vuelta atrás) para pegar en la bitácora. Termina en verde, con avisos para mirar o con una falla.
- **La Pi:** si cambió `pi-client/` desde la última vez que se llevó con el script, pregunta si llevarlo con `pi-client\deploy.ps1` (§3). Sólo con la rama abierta en la PC y sin cambios sin commitear en `pi-client/`, porque `deploy.ps1` copia la carpeta tal como está.
- **`-Simular`** arma todo en la PC y muestra los comandos de `scp` y `ssh` sin tocar la VM ni la Pi.

**A mano (respaldo, si el script no anda).** En la PC de desarrollo (PowerShell):

```powershell
cd C:\wamp64\www\intranet\apps\spui
git log -1 --oneline                                        # la versión que se lleva
git bundle create D:\VMs\spui-app.bundle fix/contenidos-duracion-video
scp D:\VMs\spui-app.bundle <usuario>@<vm>:/tmp/
```

**En la VM** (`ssh <usuario>@<vm>`):

```bash
cd /var/www/html/Intranet/apps/spui
git log -1 --oneline                                        # anotarla: es la vuelta atrás
git status --short                                          # tiene que salir vacío
git fetch /tmp/spui-app.bundle fix/contenidos-duracion-video
git merge --ff-only FETCH_HEAD && git log -1 --oneline      # tiene que dar la misma que en la PC
cd /var/www/html/Intranet
sudo -u www-data php bin/console doctrine:migrations:migrate --id=spui -n
sudo -u www-data php bin/console cache:clear --id=spui
sudo -u www-data php bin/console asset-map:compile --id=spui
sudo systemctl restart spui-telemetria
```

- **Si `git status` no sale vacío,** alguien tocó archivos en la VM: mirar qué es antes de seguir y no pisarlo.
- **Si `merge --ff-only` se niega,** la VM tiene commits que la PC no tiene. No forzar: revisar con `git log --oneline -5` en los dos lados.
- **Si `asset-map:compile` dice `Permission denied` en `public/assets/...`** (pasó el 15/12/2026):
  - **No cambiar el dueño con `chown`.** `public/` y `var/cache/` son de `mateo` a propósito y le dan escritura a `www-data` con ACL (el `+` de `ls -l`). Un `chown` desarma ese diseño.
  - **Diagnóstico:** `getfacl` sobre el archivo que nombra el error. Si dice `user:www-data:rwx  #effective:r-x` con `mask::r-x`, la máscara de la ACL le recorta la escritura. Pasa en archivos que se crearon compilando como `mateo`: el archivo nace sin escritura para el grupo, y en un archivo con ACL la máscara toma ese valor.
  - **Arreglo:** volver a aplicar las mismas entradas, lo que recalcula la máscara, y repetir la compilación:
    ```bash
    sudo setfacl -R -m u:www-data:rwX -m u:mateo:rwX public/assets
    getfacl <archivo_del_error> | grep -E 'mask|www-data'   # mask::rwx, sin "effective"
    ```
  - **Para que no vuelva:** compilar siempre como `www-data`, como en los pasos de arriba.
- **Comprobar:** igual que en §1, con `https://<nombre_vm>.<tailnet>.ts.net/Intranet/public/...` en lugar del dominio de la intranet. Entrar al panel con Ctrl+F5, para que el navegador no use el JS y el CSS viejos.

**Vuelta atrás:** `git checkout <commit_anotado>` en `apps/spui` y repetir los pasos de la VM.

### 1.2. Encender el correo de avisos

El correo (etapa 8, `06` §6.4) sale sólo con el interruptor del servidor encendido, y sólo a quien activó «Recibir correos» en sus ajustes. **Se enciende cuando Mateo lo decide.**

1. **Que el servidor pueda mandar correo:** todas las variables que nombra `config/packages/mailer.yaml` del monorepo tienen que existir, porque Symfony arma todos los transportes juntos y, si falta una, no sale ningún correo de ninguna app. SPUI usa el primero (`mail`, con `MAILER_DSN`), como viáticos. Para verlas, sin mostrar ningún valor:
   ```bash
   cd <carpeta_del_monorepo>
   cat config/packages/mailer.yaml                    # sólo nombra variables: %env(...)%
   for v in $(grep -o "%env([A-Z_]*)%" config/packages/mailer.yaml | tr -d '%' | sed 's/env(//; s/)//'); do echo "$v: $(grep -c "'$v'" .env.local.php)"; done
   ```
   Cada una tiene que dar `1`. En la VM de ensayo (23/12/2026) faltaba `CONTRATOS_MAILER_DSN` (el transporte `alternative`, de Contratos): ahí alcanza con `'CONTRATOS_MAILER_DSN' => 'null://null'` si no se prueba el correo de Contratos. En producción, el valor real lo pone quien administra la intranet.
2. **Agregar** en `.env.local.php`, dentro del `return array(...)`:
   ```php
   'SPUI_URL_PUBLICA' => 'https://intranet.unraf.edu.ar/Intranet/public',   // VM de ensayo: https://<nombre_vm>.<tailnet>.ts.net/Intranet/public
   'SPUI_CORREO_ACTIVO' => '1',
   ```
   `SPUI_CORREO_REMITENTE` sólo si no es `intranet@unraf.edu.ar`.
3. `sudo -u www-data php bin/console cache:clear --id=spui` y `sudo systemctl restart spui-telemetria`.
4. **Comprobar:** en Ajustes de notificaciones ya no dice que el envío no está activado; con «Recibir correos: Sí» y el reporte diario a una hora cercana, llega a esa hora. En `journalctl -u spui-telemetria`, las líneas «Correo: …».

**Apagarlo:** `'SPUI_CORREO_ACTIVO' => '0'` (o sacar la línea), `cache:clear` y reiniciar `spui-telemetria`. Mientras está apagado no sale nada ni se acumula: al volver a encenderlo no llega lo que pasó en el medio.

## 2. El certificado del broker (8883)

Se renueva solo cada ~60 días con el *deploy hook* de `08` §3, paso 3. **Revisar una vez por mes**, junto con §4:

```bash
# Las dos fechas tienen que coincidir. Si la del 8883 es más vieja, el hook no corrió
openssl s_client -connect intranet.unraf.edu.ar:443  -servername intranet.unraf.edu.ar </dev/null 2>/dev/null | openssl x509 -noout -enddate
openssl s_client -connect intranet.unraf.edu.ar:8883 -servername intranet.unraf.edu.ar </dev/null 2>/dev/null | openssl x509 -noout -enddate
```

Si no coinciden: `sudo /etc/letsencrypt/renewal-hooks/deploy/spui-mosquitto.sh` y repetir la comprobación. Después, averiguar por qué no corrió solo (`journalctl -u certbot`).

**Síntoma si se pasó:** todas las Pi aparecen desconectadas a la vez, las alertas no llegan, y en el journal de la Pi hay `certificate has expired` en la conexión MQTT, mientras el `Sync OK` sigue apareciendo.

## 3. Actualizar el cliente de una Pi

**Cuándo:** hay cambios en `pi-client/` (el código del reproductor, no los scripts de prueba).

Desde la PC, con la llave SSH de la Pi (`09` §18) y en una red desde la que se llegue a ella:

```powershell
cd c:\wamp64\www\intranet\apps\spui\pi-client
.\deploy.ps1 -PiHost <ip_de_la_pi> -PiUser <tu_usuario>
```

En una Pi endurecida, `sudo` pide la contraseña del usuario de administración (`09` §18), una vez o dos. El reproductor sigue corriendo como `spui` y el endurecimiento se conserva. El paso `[1/5]` muestra varios `W: Failed to fetch`: es el cortafuegos, que no deja salir a los repositorios. **No es un error:** los paquetes ya están instalados y la instalación sigue.

**Comprobar**, desde la PC:

```powershell
ssh -t <tu_usuario>@<ip_de_la_pi> "sudo spui-endurecer estado; systemctl is-active spui-reiniciar.path; systemctl show spui -p User --value; stat -c '%U:%G %a' /etc/spui/spui.env /opt/spui; cat /opt/spui/VERSION; sudo journalctl -u spui -n 30 --no-pager"
```

Lo esperado:
- el estado, con todo en ✔;
- `active`: el reinicio remoto del equipo está listo (desde el 18/12/2026; con un cliente anterior, `inactive`);
- `spui`;
- `root:spui 640` y `spui:spui 755`;
- el commit que se subió;
- en el journal, `SPUI Client iniciado` con esa versión, `Sync OK` y `MQTT: estado online publicado`.

Además, mirar que la pantalla muestre lo que corresponde. **Con varias Pi, primero una**, mirarla un día, y después el resto.

Probado sobre la Pi endurecida del banco el 15/12/2026 (bitácora).

## 4. Parches del sistema de cada Pi

Las actualizaciones **no son automáticas** (decisión de Mateo, diciembre 2026): una vez por mes, antes de cada demo y cuando se publique un fallo grave de Raspberry Pi OS o de Debian. Procedimiento completo en `09` §18.3:

```bash
sudo bash /opt/spui/hardening/endurecer.sh actualizaciones
```

La actualización corre aparte y sigue aunque se corte el SSH. Si al final dice **HACE FALTA REINICIAR**, se reinicia (`sudo reboot`) cuando no moleste, sin cortar la corriente durante el reinicio. Después, `sudo spui-endurecer estado` ya no tiene que mostrar la línea `reinicio`.

Anotar en la bitácora cada Pi, cuántas se aplicaron y si se reinició. El resumen queda en `/var/log/spui-actualizaciones.log` de la Pi, y el detalle de la última corrida en `/var/log/spui-actualizaciones-detalle.log`.

## 5. Sumar o reemplazar una Pi

1. **Si reemplaza a otra:** primero eliminar el reproductor viejo en el panel (`07` §2.4). Eliminar no se bloquea aunque esté desconectado, y revoca también su usuario del broker. Editar la pantalla sí se bloquea mientras su reproductor esté desconectado, por eso va primero.
2. Dar de alta el reproductor nuevo y anotar su clave (`07` §2.4), y asignarlo a la pantalla desde el formulario de Pantallas (`07` §2.3).
3. Instalar la Pi con `09` completo, incluido §18 (endurecimiento) y la Wi-Fi del campus (`09` §6.3).

## 6. Cambiar la clave de un reproductor

Si se filtró la clave. En el panel, ficha del reproductor → **Regenerar clave** (`07` §2.4): la anterior deja de valer de inmediato. El botón sólo funciona con el reproductor **conectado**, así que se cambia la clave en la Pi enseguida. En la Pi, `sudo nano /etc/spui/spui.env`, `SPUI_API_KEY` con la nueva, y `sudo systemctl restart spui`. La contraseña del broker sale de la clave, así que también cambia sola.

**Si se perdió la clave** (se reinstaló la Pi sin guardar su `spui.env`), el reproductor queda desconectado y no se puede regenerar. Se lo trata como un reemplazo (§5): eliminarlo, darlo de alta de nuevo y asignarlo a su pantalla. Por eso conviene guardar una copia del `spui.env` de cada Pi en un lugar seguro, nunca en el repositorio.

## 7. Mosquitto

- **Después de reinstalarlo o de un cambio grande de la VM:** `config/mosquitto/README.md`, *Recuperación ante reinstalación de Mosquitto*. Si se perdió `dynamic-security.json`, los usuarios `spui-repro-{id}` se rehacen como en `08` §3, paso 3: regenerar la clave de cada uno o recrearlos con la contraseña que ya usan.
- **Comprobar que escucha bien:** `ss -tlnp | grep -E '1883|8883|9001'`. El 1883 sólo en `127.0.0.1`; el 9001 no tiene que estar abierto en ufw.

## 8. Respaldo

| Qué | Dónde | Cómo |
|---|---|---|
| La base | Schema `spui` en el MySQL de la VM | `mysqldump --single-transaction -u <usuario> -p spui > spui_<fecha>.sql`, antes de cada actualización. **Falta confirmar** si el respaldo de MySQL de la intranet ya incluye schemas nuevos |
| Imágenes, videos y sonidos | Bucket S3, carpeta `spui/media/` | Lo cubre el respaldo del S3 de la universidad (confirmar con Infraestructura) |
| Configuración | `<intranet>/.env.local.php`, `/etc/mosquitto/`, `/etc/systemd/system/spui-telemetria.service` | El `rsync` semanal de `/var/www/html` cubre el primero; los otros dos están fuera de esa carpeta |
| El código | El repositorio | — |

La Pi no se respalda: se reinstala con `09` y la clave del reproductor.

## 9. Diagnóstico rápido

| Síntoma | Primero mirar | Dónde sigue |
|---|---|---|
| Todas las Pi desconectadas a la vez | Si el servidor responde (`curl` del §1); si el 8883 sigue vigente (§2) | `08` §5 |
| Una Pi desconectada | Si tiene corriente y red; `journalctl -u spui -n 100` en la Pi | `09` §14 |
| Las alertas no llegan, el contenido sí | El 8883: certificado (§2), ufw, el broker (`systemctl status mosquitto`) | `config/mosquitto/README.md`, *Diagnóstico* |
| Telemetría vacía en el panel | `systemctl status spui-telemetria` | `06`, MQTT |
| `certificate is not yet valid` en la Pi | La hora de la Pi: `timedatectl` | `09` §11.3 |
| Un error en el panel | `<intranet>/var/log/spui/` | — |
| El Historial de una Pi no recibe nada, o un reinicio da «La Pi no confirmó el pedido» | Que el servidor acepte los eventos: `curl -s -o /dev/null -w '%{http_code}\n' -X POST https://intranet.unraf.edu.ar/Intranet/public/api/spui/reproductores/eventos` tiene que dar `401`. Un `302` es que falta `eventos` en `config/packages/security.yaml` **del monorepo** (§1). Si da `401`: que la Pi tenga el cliente de diciembre o posterior (`journalctl -u spui \| grep "reinicio pedido"` tiene que mostrar el pedido) | `06` §5 y §6.3 |
| Una Pi desconectada con el SSH andando, y `NameResolutionError` en `journalctl -u spui` (servidor por Tailscale) | Perdió el DNS de Tailscale al cambiar o reconectar la Wi-Fi. Del momento: `sudo systemctl restart tailscaled` | `09` §16.5 |
| Un reinicio del equipo da «No se pudo hacer» | En la Pi, `systemctl status spui-reiniciar.path` (tiene que decir `active (waiting)`) | `09` §10 |

## 10. Bitácora

Una fila por intervención, la más nueva arriba. Si algo falló, se anota igual, con lo que se hizo para resolverlo.

| Fecha | Dónde | Qué se hizo | Quién | Resultado |
|---|---|---|---|---|
| 02/01/2027, tarde | VM de ensayo y Pi del banco | Pruebas de cierre (`10` §4). Para CP11 y CP12 se apagó el correo de la VM (§1.2, `SPUI_CORREO_ACTIVO` en `0`) y se volvió a encender al terminar. En la Pi se cargó el hotspot de un celular (`09` §6.3, prioridad 1) para el cambio de Wi-Fi y se borró después. `Llevar a la VM.cmd` con `fix/contraste-turquesa-tv` (`68c86a6`, en la VM y en la Pi) y después con `fix/modal-opciones-desplaza` (`0c345d7`, sólo la VM; el cliente no cambió) | Mateo | ✅ Todo en verde las dos veces, y el correo de nuevo en `1` |
| 02/01/2027 | VM de ensayo y Pi del banco | En la VM, `git reset --hard a11a8cd` (estaba en `5aad721`, el merge local de la rama de prueba, que no está en `dev`: `Llevar a la VM` no habría avanzado). `Llevar a la VM.cmd` con `fix/eventos-envio-simultaneo`: `3d50f42` en la VM y en la Pi, sin migraciones. En la Pi, el nombre de la VM con su IP de Tailscale en `/etc/hosts` (`09` §16.5, la IP con `tailscale ip -4 spui-vm`) y `endurecer.sh cortafuegos-refrescar` | Mateo | ✅ Todo en verde; `getent hosts` da la IP de Tailscale, el cortafuegos la tomó, y `Sync OK` y broker conectado |
| 02/01/2027 | Pi del banco y VM de ensayo (sesión de las capturas) | La Pi pasó a otra Wi-Fi (cargada con `09` §6.3) y quedó desconectada del CMS con el SSH andando: NetworkManager reescribió `/etc/resolv.conf` sin el DNS de Tailscale y el cliente no resolvía el nombre de la VM (`NameResolutionError`). `sudo systemctl restart tailscaled`. Al volver la red, después de unas 12 h, la VM respondió `500` a `POST /eventos` (09:45:30, `UniqueConstraintViolationException`): la Pi mandó el mismo lote dos veces a la vez. Los eventos quedaron guardados en la Pi | Mateo | ✅ Al minuto del reinicio de `tailscaled`, `Sync OK` y Conectado. De fondo: `09` §16.5 (el nombre en `/etc/hosts`, aplicado ese mismo día) y el arreglo del `500` (`fix/eventos-envio-simultaneo`, fila de arriba) |
| 30 y 31/12/2026 | VM de ensayo y Pi del banco (la Pi en casa, todo por Tailscale desde el trabajo) | `Llevar a la VM.cmd` con `dev` en `a11a8cd` (#22 y #23), en la VM y en la Pi. Pruebas por log sobre esa versión, `10` §1.2 (CP01, CP03 a CP09 y R1). Al terminar, la configuración de prueba se sacó del panel | Mateo | ✅ Todo cumple (`10` §4) |
| 29/12/2026 | VM de ensayo | La VM pasó de su rama `feature/notificaciones` (en `b4e4df7`, el merge local de `prueba/final`, que no está en `dev`) a `dev` en `35f60bb`: `git fetch` de un bundle con `dev`, `git switch -c dev FETCH_HEAD` y `git branch -D feature/notificaciones`; después `Llevar a la VM.cmd` con `dev`. `Llevar a la VM` se había negado a avanzar (`merge --ff-only`), con razón: la historia de la rama de prueba no es la de `dev`. La Pi siguió con `ef75446`, que tiene el mismo cliente | Mateo | ✅ Todo en verde; la VM queda en `dev` |
| 29/12/2026 | VM de ensayo y Pi del banco, en casa con un Smart TV | `Llevar a la VM.cmd` (§1.1): `c5f459f` (`fix/reloj-pi-ntp`) en la VM y en la Pi; después la rama local `prueba/final`, `ef75446` en la VM y en la Pi y `b4e4df7` en la VM. Sin migraciones. Prueba final de diciembre, `10` §7. La Pi se desenchufó una vez (VLC trabado, 11:58) y se cambió su cable micro-HDMI (13:16) | Mateo | ✅ Todo lo de §7; cuatro defectos corregidos en sus ramas y comprobados (`10` §4) |
| 23/12/2026 | VM de ensayo, con la Pi del banco en casa | `Llevar a la VM.cmd` (§1.1): código de `e8ed2dd` a `8596650` (migración `Version20261223131546`), `4746af6` y `5a514ee` (migración `Version20261223144610`). Correo encendido (§1.2): `CONTRATOS_MAILER_DSN` en `null://null` (faltaba y tumbaba `spui-telemetria` con `8596650`), `SPUI_URL_PUBLICA`, `SPUI_CORREO_ACTIVO=1`, y `MAILER_DSN` por la cuenta de Gmail de Mateo con `SPUI_CORREO_REMITENTE`. Prueba del correo, `10` §6.14 | Mateo | ✅ Llegaron el diario, el urgente y el semanal, que coincidió con el Historial |
| 23/12/2026 | VM de ensayo, con la Pi del banco en casa | `Llevar a la VM.cmd` (§1.1): código de `a8b4095` a `e8ed2dd`, migración `Version20261223113413`, `spui-telemetria` reiniciado. La Pi, sin cambios. Prueba de los vencimientos y alertas de la etapa 6b-2, `10` §6.13 | Mateo | ✅ Los avisos de vencimiento respetan la anticipación de cada usuario y avisan de nuevo al vencer; la alerta por terminar sale como informativo |
| 22/12/2026 | VM de ensayo, con la Pi del banco en casa | `Llevar a la VM.cmd` (§1.1): código de `1f730e2` a `a8b4095`, sin migraciones, `spui-telemetria` reiniciado. Prueba de los avisos de la etapa 6b-1, `10` §6.12 | Mateo | ✅ Los avisos de pantallas, playlists, reglas y reinicios se abren y se cierran al guardar; **Entendido** cierra el del reinicio junto con el chip |
| 22/12/2026 | VM de ensayo, con la Pi del banco en casa | Primer uso de `tools\despliegue\Llevar a la VM.cmd` (§1.1): código de `9767c28` a `1f730e2` (sin migraciones, `spui-telemetria` reiniciado) y, desde el mismo script, la Pi con `deploy.ps1` | Mateo | ✅ Resumen en verde, con un aviso por `doctrine.yaml` que era una diferencia esperable (ahora ya no se compara); `sync` y `eventos` dieron 401. La Pi quedó con `1f730e2`; `deploy.ps1` mostró la línea de arranque anterior y ahora espera la del proceso nuevo |
| 22/12/2026 | VM de ensayo, con la Pi del banco en casa | Código de `256b5e3` a `9767c28` (§1.1, `merge --ff-only`, migración `Version20261222151443`, `asset-map:compile`, `spui-telemetria` reiniciado). La Pi, sin cambios. Prueba de la página Avisos, `10` §6.11 | Mateo | ✅ La historia se actualiza sola, silenciar y quitar el silencio llegan a todos con su rastro, los filtros coinciden y el edificio borrado se quita de la base en el momento |
| 22/12/2026 | VM de ensayo, con la Pi del banco en casa | Código de `8622673` a `34b19a5` (§1.1, `merge --ff-only`, migración `Version20261222134641`, `asset-map:compile`, `spui-telemetria` reiniciado) y después a `256b5e3` (sin migraciones). La Pi, sin cambios. Prueba de las preferencias de la campana, `10` §6.10 | Mateo | ✅ Cada usuario elige tipos y edificios, la campana lo respeta sin recargar, la página se abre en el error y un edificio borrado deja de contar |
| 22/12/2026 | VM de ensayo, con la Pi del banco en casa | Código de `3a1f3a4` a `775d005` (§1.1, `merge --ff-only`, migración `Version20261221175133`, `asset-map:compile`, `spui-telemetria` reiniciado) y después a `8622673` (sin migraciones). La Pi, sin cambios. Prueba de la campana, `10` §6.9. Hubo un corte de luz en la casa de 08:47 a 09:46 | Mateo | ✅ Con `8622673`, la campana va junto con la tarjeta al desconectarse y al volver, «informa un problema» no se reabre al reiniciar, y marcar como leído llega al otro navegador |
| 21/12/2026 | VM de ensayo y Pi del banco, a distancia (Tailscale) | Código de `c62271e` a `6e42c5e` en la VM (sin migraciones; `cache:clear` y `spui-telemetria` reiniciado, porque el mantenimiento corre ahí) y en la Pi (`deploy.ps1`). Se repitió `10` §6.4.4 | Mateo | ✅ El resultado salió 66 s después de volver, con la duración completa («5 min 42 s») y sin «Problema nuevo» repetidos |
| 21/12/2026 | VM de ensayo y Pi del banco, a distancia (Tailscale) | Código de `e951294` a `c62271e` en la VM (§1.1, `merge --ff-only`, migración `Version20261220161231`) y en la Pi (`deploy.ps1`, §3). Prueba del reinicio remoto con chip y modal, `10` §6.4 | Mateo | ✅ Los cuatro casos, con el modal avanzando solo y Entendido. Quedan dos detalles del resultado y un desfase de un segundo, anotados en `10` §4 |
| 19/12/2026 | Pi del banco, en casa, con la VM de ensayo | El panel mostraba **Desconectado** con el SSH andando. Los arranques de las 18:12, las 18:41 y las 18:50 no llegaron a la VM durante minutos: el cortafuegos arrancaba con la lista del servidor vacía y, a los 20 s, Tailscale todavía no resolvía el nombre. Además, el refresco de cada 5 minutos terminaba en `failed` (IPv6 vacío con `pipefail`, desde `3395dae`). Corregido en `589800f` (`09` §18.5): `deploy.ps1`, el paso `cortafuegos` de nuevo y `confirmar`. El corte de 19:10 a 19:24 fue otra cosa: la VM no figuraba en Tailscale (`online=no`), y al volver, su reloj iba 12 minutos atrasado. Lo más probable es que la PC se haya suspendido. Además: el «Sin señal» del TV nuevo era el cable HDMI | Mateo | ✅ Lista guardada con `<ip_tailscale_del_host>` (la de la VM). El refresco terminó bien, con «Servidor: …». Después de `sudo reboot`: `Sync OK` y MQTT conectado 8 s después de arrancar el programa |
| 18/12/2026 | VM de ensayo y Pi del banco, en casa con monitor | Código de `201ffe1` a `e951294` en la VM (§1.1, `merge --ff-only`; migración del volumen; la regla de `eventos` ya estaba) y en la Pi (`deploy.ps1`, §3). Prueba del volumen por pantalla, `10` §6.8 | Mateo | ✅ `sync` y `eventos` sin clave → `401`. Contenido 30 / 100 / 0 aplicado en segundos sobre el mismo video. Con una alerta activa, 100 → 30 → 0 desde la repetición siguiente del tono. Sin red (`cortar drop 300` + reinicio del programa): arrancó con 30 / 0 de la caché. Al volver la red, 100 / 100 |
| 18/12/2026 | Pi del banco, en casa (sin pantalla), con la VM de ensayo | `deploy.ps1` (§3) con `104a8f9`: el horario energético se aplica a la hora exacta. Para arrancar la VM hubo que liberar memoria en la PC: pide 4 GB al iniciar y había 3 GB libres | Mateo | ✅ Regla de apagado a las 10:40: al guardarla, «Próximo cambio del horario energético a las 10:40»; `APAGAR pantalla por senal` a las 10:40:01. Antes esperaba al próximo sync (el 16/12, una regla de las 13:20 apagó cerca de las 13:23). El CEC del TV queda por probar con el TV conectado |
| 16/12/2026 | Pi del banco, en la oficina | **El journal no se guardaba** (Raspberry Pi OS trae `Storage=volatile`; crear `/var/log/journal` no alcanzaba): se perdió el registro del corte de las ~08:59. Se activó con `/etc/systemd/journald.conf.d/90-spui-persistente.conf` (`09` §6.1, corregido) | Mateo | ✅ `/var/log/journal/<id>` creado y `Storage=persistent` último en la config |
| 16/12/2026 | Pi del banco, en la oficina (Wi-Fi `UNRaf`) | Al llegar: la Pi arrancó sin TV, entró al Wi-Fi y a los ~10 min se desconectó (Tailscale: offline desde ~08:20; panel: Desconectado). Reinicio a las 08:31: volvió en 45 s. Señal 47 %, 5 GHz, y **ahorro de energía del Wi-Fi activado**. Se desactivó (`802-11-wireless.powersave 2` en la conexión `UNRaf` y `iw … power_save off`), `09` §6.3 | Mateo | ✅ `Power save: off` y guardado en la conexión; Tailscale directo por la red local. A confirmar durante el día que no se vuelva a cortar |
| 15/12/2026 | VM de ensayo y Pi del banco | Código a `a45527f` en la VM (§1.1) y en la Pi (`deploy.ps1`, §3): Programación a horario | Mateo | ✅ Regla de prueba de 21:00 a 21:02: la Pi anotó «Cambio de programación en 1 min», entró a las 21:00:01 y salió a las 21:02:01 (sync periódico en 5 min). El listado pasó a «En horario» y volvió a «Fuera de horario» a esas horas |
| 15/12/2026 | VM de ensayo (`spui-vm`) | Código a `8b8fa59` (§1.1): Energía con «Apagada todo el día» e íconos. Horario del piloto cargado: lunes a viernes de 8 a 15, sábado y domingo apagada todo el día | Mateo | ✅ Versión y assets verificados; `spui-telemetria` activo |
| 15/12/2026 | Pi del banco (`spui-pi-01`), por la red local | Actualizaciones del sistema (§4): 107, 82 de seguridad; reinicio por kernel (6.12.96 → 6.12.119), firmware y programa de arranque | Mateo | ✅ Arrancó con el kernel nuevo, endurecimiento intacto, `Sync OK` y MQTT `online`, cronograma en pantalla. `estado` seguía diciendo «falta reiniciar» después del reinicio: corregido en `endurecer.sh`, llega a la Pi con el próximo `deploy.ps1` |
| 15/12/2026 | Pi del banco (`spui-pi-01`), por la red local | `deploy.ps1` (§3), versión `f5eb594`, para llevar el `endurecer.sh` nuevo antes de las actualizaciones (§4) | Mateo | ✅ Endurecimiento intacto, corre como `spui`, permisos de `spui.env` y `/opt/spui` correctos, `Sync OK` y MQTT `online` contra la VM de ensayo |
| 15/12/2026 | VM de ensayo (`spui-vm`) | Código de `df0835d` a `55caa63` (§1.1): alertas con confirmación en un modal y pantallas en fichas | Mateo | ✅ Sin errores de permisos. Compilado, con los cambios en el JS y el CSS servidos; `spui-telemetria` reiniciado a las 17:14 |
| 15/12/2026 | VM de ensayo (`spui-vm`) | Código de `1e633b0` a `df0835d` con un `git bundle` (§1.1), para el piloto | Mateo | ✅ Sin migraciones; caché limpia. `asset-map:compile` falló con `Permission denied`: la máscara de la ACL de los archivos del 04/12 recortaba la escritura de `www-data`. Se arregló con `setfacl` (§1.1), sin `chown`. Compilado y `spui-telemetria` reiniciado |
| 15/12/2026 | Pi del banco (`spui-pi-01`), por Tailscale | Primer `deploy.ps1` sobre la Pi endurecida (§3), versión `7eb06de` | Mateo | ✅ Instaló como `spui`, `apt` sin salida pero sin cortar, PID nuevo, endurecimiento intacto, `Sync OK` y MQTT contra la VM de ensayo. Quedan 49 actualizaciones del sistema sin aplicar |
| 15/12/2026 | VM de producción | Relevado sin cambios: certbot con su timer, carpeta de acciones post-renovación vacía, S3 responde `200` | Mateo | ✅ `08` §1 y §2 |
| 15/12/2026 | Documentación | Se crea esta guía | Mateo | — |
