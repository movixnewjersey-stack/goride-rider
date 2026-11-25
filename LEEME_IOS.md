# GoRide Rider - iOS (TestFlight)

Bundle ID iOS: `com.goride.riderapp.mobile` (Apple Team `F2A5NYF62S`).
Android (`com.goride.rider`) NO cambia. GoRide Driver (`com.goride.driverapp.mobile`) NO se toca.
Version inicial propuesta: `1.0.0 (1)` -> `pubspec.yaml: 1.0.0+1`. Codemagic pone el numero de build (`PROJECT_BUILD_NUMBER`) y debe subir en cada envio.

## Que contiene este cambio
- `ios/` (nuevo): proyecto Xcode de Rider, copiado de Driver (que ya compila en Codemagic) y adaptado: bundle id en los 6 ajustes del proyecto, nombre "GoRide", permisos propios, sin camara ni fotos, `aps-environment` en `Runner.entitlements`, iOS minimo 15.
- La clave de Google Maps de iOS NO va en el codigo: `Info.plist` la lee de `GOOGLE_MAPS_IOS_API_KEY`, que Codemagic escribe desde una variable segura.
- `GoogleService-Info.plist` NO va en git: Codemagic lo escribe desde una variable segura y comprueba que sea de `com.goride.riderapp.mobile` y del proyecto `goride-driver-41379`.
- `codemagic.yaml` (nuevo): exige Xcode 26+, firma App Store, genera el IPA, comprueba `aps-environment` y que el IPA este firmado con el equipo `F2A5NYF62S` y el bundle id correcto. No envia a revision (`submit_to_testflight: false`).
- Servidor: el plugin `goride-rider-api` ahora tambien envia alerta visible a iPhone (antes solo Android). Hay que volver a subir el zip.

## Pasos manuales (en este orden)
1. Apple Developer > Identifiers > `GoRide Pasajeros`: confirma que **Push Notifications** esta marcado.
2. Apple Developer > Profiles > "+" > App Store Connect (distribucion): App ID `com.goride.riderapp.mobile`, el MISMO certificado de distribucion que usas para Driver, nombre `GoRide Rider AppStore`. Descarga el `.mobileprovision`.
3. Codemagic > Teams > Code signing identities > iOS provisioning profiles: sube ese perfil (el certificado ya esta).
4. Firebase (proyecto goride-driver-41379) > Agregar app > Apple: bundle `com.goride.riderapp.mobile`. Descarga `GoogleService-Info.plist`. En Configuracion del proyecto > Cloud Messaging > esa app iOS: sube TU clave APNs (.p8, con su Key ID y Team ID). La clave se configura por app: la de Driver no cubre a Rider.
5. Convierte el plist a base64 (PowerShell, sin mostrarlo) y pegalo en la variable:
```powershell
[Convert]::ToBase64String([IO.File]::ReadAllBytes("C:\RUTA\GoogleService-Info.plist")) | Set-Clipboard
```
6. Google Cloud > Credenciales > Crear clave de API: restriccion "Apps iOS" = `com.goride.riderapp.mobile`; restriccion de API = Maps SDK for iOS.
7. Codemagic > Add application: repositorio `goride-rider`, rama `ios/testflight-rider` (o main tras fusionar), configuracion `codemagic.yaml`. Crea el grupo de variables **`rider_ios_secrets`** (NO uses `ios_secrets`, es el de Driver) con dos variables seguras: `GOOGLE_SERVICE_INFO_PLIST_B64` y `GOOGLE_MAPS_IOS_API_KEY`.
8. La integracion `goride_asc` solo sirve si es de la cuenta Apple del equipo `F2A5NYF62S`; ambos identificadores aparecen en ese equipo, pero comprueba en Codemagic > Teams > Integrations que sea esa cuenta. El workflow ya falla si el IPA sale firmado con otro equipo.
9. En tu PC, sube el `pubspec.lock` actualizado (el del repo no tiene Firebase y el workflow lo exige):
```powershell
cd C:\Users\User\Downloads\goride-rider
```
```powershell
git add pubspec.lock
```
```powershell
git commit -m "pubspec.lock con Firebase"
```
10. App Store Connect > Apps > "+" Nueva app: iOS, bundle `com.goride.riderapp.mobile`, SKU p. ej. `goride-rider-ios`. El nombre "GoRide" puede estar tomado: ten una alternativa ("GoRide Pasajeros").
11. Codemagic > Start new build > workflow `ios-testflight`.

## Antes de enviar a revision de Apple (bloqueos)
- **Cuenta de prueba segura (FALTA):** Apple pedira un viaje. Hoy un viaje real se despacha a conductores en linea. No existe modo demo. Opciones: (A) modo demo en el servidor: una cuenta marcada como demo cuyos viajes se simulan sin avisar a nadie (recomendado; hay que implementarlo); (B) en la revision dejar en linea SOLO un conductor de prueba (fragil). No envies a revision sin resolver esto.
- **Eliminar cuenta:** existe en la app (menu > Eliminar mi cuenta, pide contrasena). Falta probarla en iPhone con una cuenta desechable.
- **Icono:** iOS usa el logo de marca de Driver. El Android de Rider sigue con el icono por defecto de Flutter; conviene unificarlo.
- Politica de privacidad (URL), capturas, informacion de privacidad (ubicacion, nombre, correo, telefono, token de notificaciones) y clasificacion de edad.
