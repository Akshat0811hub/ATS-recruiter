plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "com.orbitouch.ats"
    compileSdk = 34

    defaultConfig {
        applicationId = "com.orbitouch.ats"
        minSdk = 24
        targetSdk = 34
        versionCode = 1
        versionName = "1.0.0"
    }

    buildFeatures {
        buildConfig = true
    }

    flavorDimensions += "server"
    productFlavors {
        create("vercel") {
            dimension = "server"
            applicationIdSuffix = ".vercel"
            buildConfigField("String", "APP_BASE_URL", "\"https://ats-delta-flax.vercel.app\"")
            resValue("string", "app_name", "OrbiTouch ATS")
        }
        create("hostinger") {
            dimension = "server"
            buildConfigField("String", "APP_BASE_URL", "\"https://crm.orbitverify.in\"")
            resValue("string", "app_name", "OrbiTouch ATS")
        }
    }

    signingConfigs {
        create("release") {
            val ksPath = System.getenv("ANDROID_KEYSTORE_PATH")
            if (!ksPath.isNullOrBlank()) {
                storeFile = file(ksPath)
                storePassword = System.getenv("ANDROID_KEYSTORE_PASS") ?: "OrbiTouchApk2026"
                keyAlias = System.getenv("ANDROID_KEY_ALIAS") ?: "orbitouch"
                keyPassword = System.getenv("ANDROID_KEY_PASS") ?: "OrbiTouchApk2026"
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            val ksPath = System.getenv("ANDROID_KEYSTORE_PATH")
            signingConfig = if (!ksPath.isNullOrBlank()) {
                signingConfigs.getByName("release")
            } else {
                signingConfigs.getByName("debug")
            }
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    kotlinOptions {
        jvmTarget = "17"
    }
}

dependencies {
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.appcompat:appcompat:1.7.0")
    implementation("androidx.swiperefreshlayout:swiperefreshlayout:1.1.0")
    implementation("com.google.android.material:material:1.12.0")
}
