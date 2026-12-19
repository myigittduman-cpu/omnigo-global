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

pub fn open_workspace_login(address: &str) -> Result<(), String> {
    let url = workspace_login_url(address).ok_or("Giriş bağlantısı doğrulanamadı.")?;
    open_trusted(url.as_str())
}

fn workspace_login_url(address: &str) -> Option<tauri::Url> {
    let url = tauri::Url::parse(address).ok()?;
    if url.scheme() != "https" || url.port().is_some() || !url.username().is_empty()
        || url.password().is_some() || url.fragment().is_some() {
        return None;
    }
    let host = url.host_str()?;
    if host == "accounts.google.com" && url.path() == "/o/oauth2/v2/auth" {
        return gmail_authorization_url(&url).then_some(url);
    }
    if url.query().is_some() {
        return None;
    }
    let approved = match (host, url.path()) {
        ("www1.mailmatik.com", "/Mondo/lang/sys/login.aspx")
        | ("merchant.hepsiburada.com", "/")
        | ("so.n11.com", "/selleroffice/")
        | ("satici.idefix.com", "/auth/login")
        | ("merchant.pttavm.com", "/magaza-giris")
        | ("isortagim.pazarama.com", "/")
        | ("satisortagim.koctas.com.tr", "/")
        | ("partner.trendyol.com", "/auth/login")
        | ("sellercentral.amazon.com.tr", "/home")
        | ("seller.ciceksepeti.com", "/")
        | ("teknosatr-prod.mirakl.net", "/") => true,
        (_, "/login") => host.strip_suffix(".mirakl.net")
            .is_some_and(|label| label.starts_with("mediamarkt") && seller_host_label(label)),
        (_, "/admin") => host.strip_suffix(".myshopify.com").is_some_and(seller_host_label),
        _ => false,
    };
    approved.then_some(url)
}

fn gmail_authorization_url(url: &tauri::Url) -> bool {
    let fields: std::collections::BTreeMap<_, _> = url.query_pairs().collect();
    let field = |name: &str| fields.get(name).map(|value| value.as_ref());
    let base64url = |value: &str| {
        value.len() == 43 && value.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_')
    };
    fields.len() == 10 && url.query_pairs().count() == 10
        && field("client_id").is_some_and(|id| id.len() <= 207 && id.ends_with(".apps.googleusercontent.com"))
        && matches!(field("redirect_uri"), Some("https://yonetim.omnigoglobal.com/api/gmail/callback"))
        && field("response_type") == Some("code")
        && field("scope") == Some("https://www.googleapis.com/auth/gmail.modify")
        && field("state").is_some_and(base64url)
        && field("code_challenge").is_some_and(base64url)
        && field("code_challenge_method") == Some("S256")
        && field("access_type") == Some("offline")
        && field("prompt") == Some("consent select_account")
        && field("login_hint").is_some_and(|email| {
            email.len() <= 254 && email.contains('@') && !email.chars().any(char::is_control)
        })
}

fn seller_host_label(label: &str) -> bool {
    (1..=63).contains(&label.len()) && !label.starts_with('-') && !label.ends_with('-')
        && label.bytes().all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'-')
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
    fn workspace_logins_accept_the_portal_seller_destinations() {
        for address in [
            "https://www1.mailmatik.com/Mondo/lang/sys/login.aspx",
            "https://merchant.hepsiburada.com/",
            "https://so.n11.com/selleroffice/",
            "https://satici.idefix.com/auth/login",
            "https://merchant.pttavm.com/magaza-giris",
            "https://isortagim.pazarama.com/",
            "https://satisortagim.koctas.com.tr/",
            "https://partner.trendyol.com/auth/login",
            "https://sellercentral.amazon.com.tr/home",
            "https://seller.ciceksepeti.com/",
            "https://mediamarkt-example.mirakl.net/login",
            "https://teknosatr-prod.mirakl.net/",
            "https://example-shop.myshopify.com/admin",
        ] {
            assert_eq!(super::workspace_login_url(address).unwrap().as_str(), address);
        }
    }

    #[test]
    fn workspace_logins_require_the_approved_origin_and_path() {
        for address in [
            "http://so.n11.com/selleroffice/",
            "https://merchant.hepsiburada.com:444/",
            "https://other.example.test/",
            "https://so.n11.com/",
            "https://user@so.n11.com/selleroffice/",
            "https://www1.mailmatik.com/Mondo/lang/sys/login.aspx?other=value",
            "https://example-shop.myshopify.com/admin#other",
            "https://unrelated.mirakl.net/login",
            "https://sub.example-shop.myshopify.com/admin",
        ] {
            assert!(super::workspace_login_url(address).is_none(), "{address}");
        }
    }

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
