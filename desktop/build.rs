fn main() {
    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("windows") {
        cc::Build::new().cpp(true).flag_if_supported("/std:c++17").flag_if_supported("/EHsc")
            .file("src/whatsapp_target.cpp").compile("omnigo_whatsapp_target");
        cc::Build::new().cpp(true).flag_if_supported("/std:c++17")
            .file("src/tray_popup.cpp").compile("omnigo_tray_popup");
        println!("cargo:rustc-link-lib=gdi32");
        println!("cargo:rustc-link-lib=windowsapp");
        println!("cargo:rerun-if-changed=src/tray_popup.cpp");
        println!("cargo:rerun-if-changed=src/whatsapp_target.cpp");
        if std::env::var("CARGO_CFG_TARGET_ARCH").as_deref() == Ok("x86_64") {
            build_arm64_share();
        }
    }
    println!("cargo:rerun-if-changed=../public/assets/omnigo-logo.png");
    let logo=include_bytes!("../public/assets/omnigo-logo.png");
    if std::fs::read("shell/welcome-logo.png").ok().as_deref()!=Some(logo.as_slice()) {
        std::fs::write("shell/welcome-logo.png",logo).expect("Karşılama logosu hazırlanamadı");
    }
    for (path, contents) in [
        ("transition-screen.css", include_bytes!("../public/transition-screen.css").as_slice()),
        ("transition-ambient.js", include_bytes!("../public/transition-ambient.js").as_slice()),
        ("transition-slogans.js", include_bytes!("../public/transition-slogans.js").as_slice()),
        ("entry-logo-motion.js", include_bytes!("../public/entry-logo-motion.js").as_slice()),
        ("motion.js", include_bytes!("../public/motion.js").as_slice()),
        ("workspace-globe.js", include_bytes!("../public/workspace-globe.js").as_slice()),
    ] {
        println!("cargo:rerun-if-changed=../public/{path}");
        let target = format!("shell/{path}");
        if std::fs::read(&target).ok().as_deref() != Some(contents) {
            std::fs::write(target, contents).expect("Açılış animasyonu hazırlanamadı");
        }
    }
    tauri_build::try_build(tauri_build::Attributes::new().app_manifest(
        tauri_build::AppManifest::new().commands(&["save_report", "share_report", "desktop_action", "remembered_login", "persistent_session", "notify_order", "preview_order_sound", "background_action"]),
    )).expect("Masaüstü izinleri hazırlanamadı");
}

fn build_arm64_share() {
    let out=std::path::PathBuf::from(std::env::var_os("OUT_DIR").expect("OUT_DIR"));
    let executable=out.join("omnigo-whatsapp-arm64.exe");
    // A build without the optional cross-toolchain keeps Windows' existing share picker.
    let Ok(compiler)=cc::Build::new().cpp(true).target("aarch64-pc-windows-msvc")
        .no_default_flags(true).try_get_compiler() else {
        println!("cargo:warning=ARM64 MSVC toolchain unavailable; the ARM64 share helper was not bundled");
        std::fs::write(executable, []).expect("ARM64 share placeholder");
        return;
    };
    let source=std::env::current_dir().expect("Desktop project directory").join("src/whatsapp_target.cpp");
    let built=compiler.to_command().current_dir(out).args([
        "/nologo", "/MT", "/EHsc", "/std:c++17", "/DOMNIGO_ARM64_SHARE_HELPER", "/Fe:omnigo-whatsapp-arm64.exe",
    ]).arg(source).args(["/link", "/MACHINE:ARM64", "windowsapp.lib", "user32.lib"])
        .output().expect("ARM64 share helper compiler");
    assert!(built.status.success(),"ARM64 share helper build failed: {}",String::from_utf8_lossy(&built.stdout));
}
