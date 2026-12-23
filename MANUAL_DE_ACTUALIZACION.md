# Manual de Actualización en Producción - TaxImportEC

Este documento describe el procedimiento para actualizar la aplicación TaxImportEC a su última versión en un entorno de producción.

## Introducción

Actualizar una aplicación en producción es un proceso delicado. Es crucial seguir estos pasos para asegurar que la aplicación se actualice sin interrupciones significativas para los usuarios y sin pérdida de datos.

Este manual asume que la aplicación ya fue instalada siguiendo el `MANUAL_DE_INSTALACION.md`.

## Antes de Empezar: Copia de Seguridad

**¡IMPORTANTE!** Antes de iniciar cualquier proceso de actualización, es **altamente recomendable** realizar una copia de seguridad completa de su base de datos. Si algo sale mal durante las migraciones, podrá restaurar la base de datos a su estado anterior.

Para una base de datos PostgreSQL, puede usar el comando `pg_dump`:

```bash
pg_dump -U su_usuario_de_db -h localhost su_base_de_datos > backup_fecha.sql
```

## Pasos para la Actualización

Siga estos pasos en el directorio raíz de su aplicación (e.g., `/var/www/TaxImportEC_TLC-china`).

### 1. Activar el Modo de Mantenimiento

Para evitar que los usuarios accedan a la aplicación mientras se actualiza, ponga la aplicación en modo de mantenimiento. Esto mostrará una página de "Servicio no disponible" a todos los visitantes.

```bash
php artisan down
```

### 2. Obtener el Código Más Reciente

Descargue los últimos cambios del código fuente desde el repositorio de Git.

```bash
git pull
```

### 3. Instalar Dependencias de Composer

Instale o actualice las dependencias de PHP. Es importante usar las mismas flags que en la instalación para optimizar para producción.

```bash
composer install --no-dev --optimize-autoloader
```

### 4. Ejecutar Migraciones y Sincronización Arancelaria Oficial (SENAE Live)

Aplique las migraciones incrementales de estructura y saneamiento (**nunca** ejecute `migrate:fresh` en producción, ya que borraría usuarios y cálculos existentes):

```bash
php artisan migrate --force
```

Luego actualice los catálogos base y sincronice el Arancel Nacional (VII Enmienda, tributos MFN/específicos/ICE y preferencias TLC China `0808`) directamente contra SENAE en vivo:

```bash
php artisan db:seed --class=IceTaxSeeder --force
php artisan db:seed --class=SenaeLiberationSeeder --force
php artisan senae:sync-arancel
```

*(Nota: la aplicación carga Bootstrap 5.1 y Font Awesome desde CDN, por lo que **no** requiere ejecutar `npm install` ni `npm run build`).*

### 6. Limpiar y Cachear la Configuración

Después de actualizar el código y las dependencias, es fundamental limpiar todas las cachés antiguas. Esto asegura que Laravel utilice la nueva configuración y las nuevas rutas.

**Importante:** Primero limpie todas las cachés con los comandos `clear`:

```bash
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear
php artisan optimize:clear
```

Luego, opcionalmente puede regenerar las cachés para optimizar el rendimiento en producción:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### 7. Desactivar el Modo de Mantenimiento

Una vez que todos los pasos anteriores se hayan completado correctamente, la aplicación estará lista para volver a estar en línea. Desactive el modo de mantenimiento.

```bash
php artisan up
```

La aplicación ahora está actualizada y disponible para los usuarios.

## Configuración de Seguridad y Google reCAPTCHA v3

Para activar la protección invisible contra registros automatizados y bots, agregue las siguientes variables al archivo `.env`:

```env
# Google reCAPTCHA v3 (Invisible)
RECAPTCHA_SITE_KEY=tu_clave_de_sitio_publica
RECAPTCHA_SECRET_KEY=tu_clave_secreta_privada
RECAPTCHA_MIN_SCORE=0.5
```

### Auditoría y Limpieza de Usuarios Bots Existentes

Puede auditar o purgar cuentas bot que se hayan registrado con correos temporales o sin cálculos:

```bash
# Listar usuarios sospechosos (0 cálculos y correos temporales/desechables)
php artisan users:audit-bots

# Listar todos los usuarios con 0 cálculos
php artisan users:audit-bots --all-empty

# Desactivar en masa las cuentas detectadas
php artisan users:audit-bots --action=deactivate

## Códigos Liberatorios SENAE (TPNG) y Exoneración de IVA (0%)

La versión incluye soporte nativo para códigos liberatorios aduaneros (ej. TPNG `0672` para maquinaria y partes agrícolas con IVA al 0% según LORTI Art. 55 Num. 5):

1. **Poblar el catálogo de códigos liberatorios en la base de datos:**
   ```bash
   php artisan db:seed --class=SenaeLiberationSeeder --force
   ```
2. **Gestión Administrativa:**
   Acceda a `/admin/liberations` para gestionar códigos oficiales (`0672`, `0411`, `0671`, etc.) o registrar nuevas liberaciones aduaneras.
3. **Uso en Archivos CSV:**
   Los archivos CSV admiten las columnas `liberation_code`, `iva_exempt`, `iva_exempt_reason`, `tariff_exempt` y `tariff_exempt_reason`. Al importar un ítem con código `0672`, el sistema fija automáticamente la tarifa 0% de IVA y reduce el costo total y precio de venta con precisión legal.

Con estos pasos, su aplicación TaxImportEC estará actualizada y funcionando con la última versión del código.
