# Sistema de Control Patrimonial

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://enec.gob.gt/wp-content/uploads/2022/05/ENEC-BLANCO-120.png">
    <img src="public/images/logo2.png" alt="LOGO ENEC" width="150">
  </picture>
</p>

El Sistema de Control Patrimonial (SGP) es una aplicación web desarrollada con Laravel y Orchid para la Unidad de Activos Fijos de la Escuela Nacional de Enfermería de Cobán. Permite llevar el inventario de bienes de la institución, saber en todo momento a quién está asignado cada bien y emitir las tarjetas de responsabilidad que respaldan cada movimiento.

Reemplaza el control en hojas de Excel: el estado de cada bien (disponible, asignado, en mal estado, de baja o sustraído) lo define la última tarjeta que lo menciona, y las tarjetas se generan en PDF con el formato autorizado por la Contraloría General de Cuentas, con su numeración consecutiva y el saldo de cada funcionario.

## Funcionalidades

- **Inventario de bienes:** registro por número SICOIN, descripción, valor, categoría, libro y folio, con carga masiva desde Excel e historial de cada bien.
- **Funcionarios y cargos:** catálogo del personal con su kardex de bienes asignados.
- **Tarjetas de responsabilidad:** asignación y descargo de bienes, numeradas y repartidas en hojas automáticamente, con saldos "vienen" y "van".
- **Descargos en dos pasos:** el asistente o el encargado prepara el descargo y el encargado genera las tarjetas en lote.
- **Bienes en mal estado:** libro propio a cargo del encargado vigente, con salida por reparación o baja.
- **Bajas y sustracciones:** los bienes salen del inventario activo pero conservan su historial.
- **Reportes:** constructor de reportes personalizados en PDF o Excel.
- **Roles y seguridad:** administrador, encargado y asistente de activos fijos, cada uno con sus permisos; contraseña temporal obligatoria al primer ingreso.

## Tecnología

- PHP 8.2 o superior
- Laravel 12
- Orchid Platform 14
- barryvdh/laravel-dompdf (tarjetas y reportes en PDF)
- maatwebsite/excel (importaciones y reportes en Excel)
- Pest (pruebas automáticas)

## Instalación

```bash
git clone https://github.com/Asistente-informatica-ENEC/SGP.git
cd SGP
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan orchid:admin admin admin@admin.com <contraseña>
php artisan db:seed --class=RolesSeeder
npm install && npm run build
php artisan storage:link
```

Después, entre a `/admin` con la cuenta de administrador, cree los usuarios con su rol, vincule a cada uno con su funcionario y marque al encargado de activos fijos vigente.

Para ejecutar las pruebas:

```bash
php artisan test
```

## Documentación

El diseño final del sistema y el manual de usuario están en la carpeta [`docs/`](docs/), en PDF y en Word.

---

<p align="center">Escuela Nacional de Enfermería de Cobán e INDAPSV</p>
