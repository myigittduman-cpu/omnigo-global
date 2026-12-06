const WEBSITE: &str = "https://www.omnigoglobal.com/";

/// The caller cannot provide a command or URL; only the public Omnigo site opens.
pub fn open() -> Result<(), String> {
    open_trusted(WEBSITE)
}

pub fn storefront_url(company: u32) -> Result<String, String> {
    if company == 0 || company > i32::MAX as u32 { return Err("Mağaza seçimi geçersiz.".into()); }
    Ok(format!("https://yonetim.omnigoglobal.com/storefront-web.html?company={company}"))
}

pub fn open_storefront(company: u32) -> Result<(), String> {
    open_trusted(&storefront_url(company)?)
}

pub fn management_url(origin: &str, company: u32, site: &str) -> Result<String, String> {
    if !matches!(origin, "yonetim.omnigoglobal.com" | "portal.omnigoglobal.com")
        || company == 0 || company > i32::MAX as u32 || site.len() != 32
        || !site.bytes().all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b)) {
        return Err("Site yönetim bağlantısı geçersiz.".into());
    }
    Ok(format!("https://{origin}/website-management.html?company={company}&site={site}"))
}

pub fn open_management(origin: &str, company: u32, site: &str) -> Result<(), String> {
    open_trusted(&management_url(origin, company, site)?)
}

fn open_trusted(address: &str) -> Result<(), String> {
    #[cfg(windows)]
    {
        use windows::core::PCWSTR;
        use windows::Win32::Foundation::HWND;
        use windows::Win32::UI::{Shell::ShellExecuteW, WindowsAndMessaging::SW_SHOWNORMAL};
        let verb: Vec<u16> = "open\0".encode_utf16().collect();
        let url: Vec<u16> = address.encode_utf16().chain(Some(0)).collect();
        let result = unsafe { ShellExecuteW(Some(HWND::default()), PCWSTR(verb.as_ptr()), PCWSTR(url.as_ptr()), PCWSTR::null(), PCWSTR::null(), SW_SHOWNORMAL) };
        if (result.0 as isize) <= 32 { return Err("Web sitesi tarayıcıda açılamadı.".into()); }
    }
    #[cfg(not(windows))]
    {
        let command = if cfg!(target_os = "macos") { "open" } else { "xdg-open" };
        std::process::Command::new(command).arg(address).spawn().map_err(|_| "Web sitesi tarayıcıda açılamadı.".to_string())?;
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    #[test]
    fn management_url_stays_on_the_current_portal() {
        let site = "a".repeat(32);
        assert_eq!(super::management_url("portal.omnigoglobal.com", 2, &site).unwrap(),
            format!("https://portal.omnigoglobal.com/website-management.html?company=2&site={site}"));
        assert!(super::management_url("elsewhere.test", 2, &site).is_err());
        assert!(super::management_url("portal.omnigoglobal.com", 2, "../unsafe").is_err());
    }
    #[test]
    fn storefront_browser_address_cannot_change_origin_or_contain_credentials() {
        assert_eq!(super::storefront_url(2).unwrap(), "https://yonetim.omnigoglobal.com/storefront-web.html?company=2");
        assert!(super::storefront_url(0).is_err());
        assert!(super::storefront_url(u32::MAX).is_err());
    }
}
