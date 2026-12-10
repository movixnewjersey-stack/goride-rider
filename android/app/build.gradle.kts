import java.util.Properties

plugins {
    id("com.android.application")
    // Firebase: lee android/app/google-services.json (no está en git)
    id("com.google.gms.google-services")
    id("org.jetbrains.kotlin.android")
    id("dev.flutter.flutter-gradle-plugin")
}

// Firma de release: android/key.properties (local, NO va a git) o variables CM_* de Codemagic.
val keystoreProps = Properties().apply {
    val f = rootProject.file("key.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}
fun signingValue(propKey: String, envKey: String): String? =
    keystoreProps.getProperty(propKey) ?: System.getenv(envKey)

android {
    namespace = "com.goride.rider"
    compileSdk = 36
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "com.goride.rider.app"
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        create("release") {
            val storePath = signingValue("storeFile", "CM_KEYSTORE_PATH")
            if (storePath != null) {
                storeFile = file(storePath)
                storePassword = signingValue("storePassword", "CM_KEYSTORE_PASSWORD")
                keyAlias = signingValue("keyAlias", "CM_KEY_ALIAS")
                keyPassword = signingValue("keyPassword", "CM_KEY_PASSWORD")
            }
        }
    }

    buildTypes {
        release {
            val hasReleaseKey = signingConfigs.getByName("release").storeFile != null
            if (hasReleaseKey) {
                signingConfig = signingConfigs.getByName("release")
            } else if (System.getenv("REQUIRE_RELEASE_SIGNING") == "true") {
                // En CI nunca se debe generar un paquete de Play firmado con la llave de depuración.
                throw GradleException("Falta la llave de firma de release (key.properties o CM_KEYSTORE_PATH).")
            } else {
                // Solo para pruebas locales (flutter run --release). Play rechaza este paquete.
                signingConfig = signingConfigs.getByName("debug")
            }
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}