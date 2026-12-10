# CoDi Checkout para WooCommerce

Plugin de WordPress que permite a cualquier tienda WooCommerce **cobrar con CoDi** (el sistema de cobros digitales de Banxico) usando la [API de Pey](https://docs.pey.mx). El cliente escanea un QR con la app de su banco y el pedido se confirma solo en segundos. **Sin comisiones de tarjeta.** Y si van a pagar entre varios, cada quien paga su parte.

<p align="center">
  <a href="https://youtu.be/ciZd41MTdFc"><img src="docs/img/video.png" alt="Ver el video de la demo (2:20)" width="720"></a>
</p>

<p align="center">
  <a href="https://youtu.be/ciZd41MTdFc"><img src="https://img.shields.io/badge/▶_Ver_video-2:20-red?style=for-the-badge" alt="Ver video"></a>
  <a href="https://codi-demo-18-224-99-9.sslip.io"><img src="https://img.shields.io/badge/Probar_la_demo-tienda_en_vivo-0f766e?style=for-the-badge" alt="Probar la demo"></a>
  <a href="https://github.com/AlexRegueyra/codi-checkout/releases/latest/download/codi-checkout.zip"><img src="https://img.shields.io/badge/Descargar_plugin-.zip-21759b?style=for-the-badge&logo=wordpress" alt="Descargar plugin"></a>
<br><a href="https://github.com/AlexRegueyra/codi-checkout/actions/workflows/ci.yml"><img src="https://github.com/AlexRegueyra/codi-checkout/actions/workflows/ci.yml/badge.svg" alt="CI: pruebas, cdk synth y Plugin Check"></a>
</p>

> Construido para el **[Hackatón México 2026](https://pey.build)** · Participa en el **premio general** y en el **Bounty de WordPress** (WordPress + AWS CDK + Lambda en Python + DynamoDB) · Hecho con la [API de Pey](https://docs.pey.mx).

| El cliente paga con su banco | Pagar entre varios |
| :---: | :---: |
| <img src="docs/img/qr.png" alt="Página de pago con el QR de CoDi" width="360"> | <img src="docs/img/pagar-entre-varios.png" alt="Cuenta dividida: una persona pagó con cobro al celular y otra con QR" width="360"> |
| Escanea el QR y el pedido se confirma solo. | Una persona recibe el cobro en su celular y otra paga con su QR. |

<p align="center"><img src="docs/img/pedido-admin.png" alt="Recuadro CoDi en el pedido: estado, partes y transacciones" width="860"><br><em>En el panel, cada pedido muestra el cobro en vivo: quién pagó, cuánto y con qué transacción.</em></p>

## Qué hace

- **Pago con QR de CoDi**: en el checkout aparece "Paga con CoDi". Al confirmar, el cliente ve un QR y un contador de vencimiento, y la página se actualiza sola al llegar el pago.
- **Pagar entre varios**: el cliente puede dividir el pedido entre 2 y 10 personas. Cada persona recibe:
  - su propio QR, o
  - **el cobro directo en la app de su banco** si escribe su número de celular (notificación push de CoDi).

  Una barra muestra en vivo quién ya pagó, y el pedido se confirma cuando entra el total.
- **Productos digitales**: al confirmarse el pago, WooCommerce entrega automáticamente las descargas por correo.
- **Confirmación aunque el cliente cierre la página**: un barrido en segundo plano (WP-Cron, cada 2 minutos) confirma los pedidos pagados.
- **QR vencido**: el cliente genera uno nuevo sobre el mismo pedido con un botón; se rechaza si ya entró algún pago.
- **Funciona con los dos checkouts de WooCommerce**: el de bloques (el actual por defecto) y el clásico. Es compatible con HPOS.
- **Panel de administración**: botón **Probar conexión**, aviso si falta configurar algo y un recuadro **CoDi** en cada pedido con el estado del cobro en vivo (pagado, parcial, partes y transacciones).
- **Multiidioma**: los textos están en inglés y se incluyen traducciones al español (`es_MX`, `es_ES`), así que el plugin sigue el idioma de la tienda. Para agregar otro idioma basta con traducir `languages/codi-checkout.pot`.

> ✅ **Probado con pagos reales**: con QR desde Banamex y BanCoppel, y una cuenta dividida pagada con cobro al celular + QR (es lo que se ve en el video). Los webhooks de Pey llegaron firmados y los pedidos se confirmaron solos.
>
> ✅ **Pasa la revisión oficial de WordPress** ([Plugin Check](https://wordpress.org/plugins/plugin-check/)) sin errores.

## Arquitectura

```
 Tienda WooCommerce                    AWS (desplegado 100% con CDK)                     Pey / Banxico
┌──────────────────┐  POST /charges   ┌──────────────────────────────────┐  /codi/qr   ┌─────────┐
│ Plugin CoDi       │ ───────────────▶ │ API Gateway (HTTP) → Lambda (Py) │ ──────────▶ │ API Pey │
│ (PHP + JS)        │  GET /charges/id │                                  │  /codi/pn   │         │
│                   │ ◀─────────────── │ DynamoDB: cobros, partes y       │ ◀────────── │         │
└──────────────────┘   (polling)      │ transacciones (idempotencia)     │  webhook    └─────────┘
                                       └──────────────────────────────────┘
```

- **La tienda nunca expone un endpoint público**: el plugin consulta el estado del cobro al backend, y solo el backend recibe los webhooks de Pey. Funciona igual en hosting compartido que detrás de un firewall.
- **La llave de API de Pey nunca vive en WordPress**: está en AWS SSM Parameter Store (SecureString). La tienda se autentica con su propia llave.
- **Webhooks verificados** con firma [Standard Webhooks](https://www.standardwebhooks.com) (HMAC-SHA256), con ventana de 5 minutos contra repetición.
- **Idempotente**: cada `transactionId` se aplica una sola vez aunque Pey reenvíe el webhook. Como la API de Pey no documenta llave de idempotencia ni tiene sandbox, los cobros nunca se reintentan a ciegas.
- **Pagos parciales**: el backend acumula lo pagado por cobro y por parte. Los estados son `PENDING → PARTIAL → PAID`.

| Ruta | Quién la llama | Para qué |
|---|---|---|
| `GET /health` | tienda | prueba de conexión (botón "Probar conexión" del plugin) |
| `POST /charges` | tienda | crea el cobro y el QR de CoDi |
| `GET /charges/{id}` | tienda | estado, total pagado y partes |
| `POST /charges/{id}/split` | tienda | divide en N partes (QR o push al celular) |
| `POST /webhooks/{proveedor}` | proveedor | p. ej. `/webhooks/pey`: `codi.qr.payment_received`, `codi.pn.payment_received` |

### Proveedor intercambiable

Todo lo que es específico de Pey vive en [`backend/lambda/providers/pey.py`](backend/lambda/providers/pey.py), detrás de una interfaz común ([`providers/base.py`](backend/lambda/providers/base.py)): `create_qr`, `create_push`, `verify_webhook` y `parse_webhook`. El resto (cobros, pagos divididos, idempotencia y el plugin completo) no sabe qué proveedor hay detrás.

Para cambiar a otro proveedor de CoDi/SPEI:
1. Se implementa su módulo y se registra en `providers/__init__.py`.
2. Se cambia el parámetro `/codi-checkout/provider` (por ejemplo con `./scripts/configurar.sh`, opción 4).

El plugin y las tiendas no se tocan.

## Instalación

### 1. Backend en AWS

Requisitos: cuenta de AWS, AWS CLI configurado, Node.js y Python 3.12 o más nuevo.

```bash
cd backend
python3 -m venv .venv && .venv/bin/pip install -r requirements.txt

# Cuentas nuevas con "plan gratuito" (proyectos de AWS) solo permiten us-east-2
export AWS_REGION=us-east-2
PATH=$PWD/.venv/bin:$PATH npx aws-cdk@2 bootstrap
PATH=$PWD/.venv/bin:$PATH npx aws-cdk@2 deploy
```

`cdk deploy` imprime `ApiUrl` y `PeyWebhookUrl`. Después configura las llaves con el asistente:

```bash
./scripts/configurar.sh   # 1) llave del proveedor  2) secreto de webhooks  3) llave de tienda  4) cambiar de proveedor  5) ver datos
```

El asistente pide las llaves sin mostrarlas y las guarda cifradas en AWS SSM (SecureString); nunca quedan en archivos ni en el código. **Los cambios aplican en máximo 5 minutos, sin redesplegar.**

| Parámetro SSM | Tipo | Para qué |
|---|---|---|
| `/codi-checkout/store-key` | SecureString | secreto compartido con el plugin |
| `/codi-checkout/provider` | String (opcional) | proveedor activo; por defecto `pey` |
| `/codi-checkout/pey-api-key` | SecureString | llave de API de Pey |
| `/codi-checkout/pey-webhook-secret` | SecureString | secreto de firma de webhooks (`whsec_...`) |

### 2. Webhook en Pey

1. Entra a [portal.pey.mx](https://portal.pey.mx) → **Desarrollador**.
2. En el engrane de tu llave de API, registra la `PeyWebhookUrl`.
3. Copia el secreto de firma (`whsec_...`) y guárdalo con `./scripts/configurar.sh` (opción 2).

### 3. Plugin en WordPress

1. Genera el zip con `./scripts/build-zip.sh` (o descárgalo de los *Releases*). Instálalo en **Plugins → Añadir nuevo → Subir plugin** y actívalo.
2. Ve a **WooCommerce → Ajustes → Pagos → CoDi (Pey)**.
3. Pega la `ApiUrl` y la llave de tienda (`./scripts/configurar.sh`, opción 5) y dale **Probar conexión**.
4. Opcional, por tienda: **minutos para pagar** (6 a 60), **cuenta destino** (ID de la cuenta bancaria en el proveedor) y **máximo de personas** al dividir la cuenta.
5. La moneda de la tienda debe ser **MXN**. Si falta algo, el plugin muestra un aviso en el panel con un link a sus ajustes.

> En tiendas con poco tráfico, WP-Cron solo corre cuando alguien visita el sitio. Para que el barrido sea puntual, configura un cron real del sistema que llame `wp-cron.php`. Es la recomendación estándar de WordPress.

## Usa la API desde cualquier plataforma

El plugin es solo un cliente. Todo el cobro vive en la API del backend, así que cualquier sistema que haga peticiones HTTP puede usarla: otra tienda (Shopify, una tienda a la medida), una app móvil, un punto de venta o un sistema de facturación.

| Método | Ruta | Para qué |
| --- | --- | --- |
| `POST` | `/charges` | Crea un cobro con su QR de CoDi |
| `GET` | `/charges/{id}` | Estado del cobro: `PENDING`, `PARTIAL` o `PAID`, con transacciones y partes |
| `POST` | `/charges/{id}/split` | Divide la cuenta entre 2 y 10 personas (QR o cobro directo al celular) |
| `POST` | `/charges/{id}/renew-parts` | QR nuevos solo para quienes faltan, cuando venció el tiempo |
| `GET` | `/health` | Verifica la conexión y el proveedor |
| `POST` | `/webhooks/{provider}` | Lo llama el proveedor de pagos; verifica la firma |

Las rutas de `/charges` piden el encabezado `x-store-key` con la llave de tienda. **Esa llave va en tu servidor, nunca en una app o página que el cliente pueda inspeccionar.**

**1. Crear un cobro**

```bash
curl -X POST "$API_URL/charges" \
  -H "x-store-key: $STORE_KEY" -H "content-type: application/json" \
  -d '{"amount": "250.00", "orderId": "A-1001", "concept": "Pedido A-1001"}'
```

Responde `201` con `chargeId`, `qrImage` (la imagen del QR para mostrar), `qrString` y `expiresAt`. Opcionales: `expiresIn` (segundos, de 360 a 3600) y `account` (cuenta destino en el proveedor).

**2. Dividir la cuenta (opcional)**

```bash
curl -X POST "$API_URL/charges/$CHARGE_ID/split" \
  -H "x-store-key: $STORE_KEY" -H "content-type: application/json" \
  -d '{"parts": 2, "phones": ["5512345678", ""]}'
```

Cada parte con celular recibe el cobro directo en la app de su banco; las que van vacías reciben su propio QR. Si un celular no está registrado en CoDi, esa parte recibe un QR en su lugar.

**3. Saber si ya pagaron**

```js
const res = await fetch(`${API_URL}/charges/${chargeId}`, { headers: { "x-store-key": STORE_KEY } });
const { status, paidTotal, parts, refunds } = await res.json();
if (status === "PAID") { /* confirmar el pedido */ }
```

El backend recibe la confirmación del banco por webhook, así que basta con consultar el estado (por ejemplo, cada 3 segundos mientras el cliente está en la pantalla de pago, y en un proceso periódico para los que cerraron la página). Si alguien paga de más, `refunds` dice cuánto devolver y a qué cuenta.

## Desarrollo local (sin AWS ni dinero real)

```bash
./scripts/setup-store.sh                          # tienda demo en http://localhost:8080 (admin/admin); correos en http://localhost:8025
cd backend && .venv/bin/python local_server.py    # backend local con Pey simulado (llave: dev-store-key)
./scripts/simular-pago.sh <pedido> [parte]        # simula un pago firmado como lo haría Pey
.venv/bin/pytest -q tests                         # pruebas del backend
```

En el plugin, la URL del backend local es `http://host.docker.internal:8787`.

## Licencia

MIT
