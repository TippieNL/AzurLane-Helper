package io.github.tippienl.alcompanion

import android.app.Application
import android.content.Context

open class AlcApplication : Application() {
    lateinit var container: AppContainer
        private set

    override fun onCreate() {
        super.onCreate()
        container = createContainer()
    }

    /** Overridden only by the JVM UI tests, which have no Android Keystore. */
    protected open fun createContainer(): AppContainer = AppContainer(this)
}

val Context.appContainer: AppContainer
    get() = (applicationContext as AlcApplication).container
