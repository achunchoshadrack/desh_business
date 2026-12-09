const { app, BrowserWindow, shell } = require("electron");
const path = require("node:path");

const APP_URL = "https://business.shadowsupplyglobal.com/";
const APP_ORIGIN = new URL(APP_URL).origin;
const APP_PATH = new URL(APP_URL).pathname;

function isAppUrl(value) {
  try {
    const url = new URL(value);
    return (
      url.origin === APP_ORIGIN &&
      (url.pathname === APP_PATH.slice(0, -1) ||
        url.pathname.startsWith(APP_PATH))
    );
  } catch {
    return false;
  }
}

function openExternal(value) {
  let url;
  try {
    url = new URL(value);
  } catch {
    return;
  }

  if (url.protocol !== "http:" && url.protocol !== "https:") {
    return;
  }

  void shell.openExternal(url.href).catch((error) => {
    console.error("Could not open external link:", error);
  });
}

function handleNavigation(event, value) {
  if (isAppUrl(value)) {
    return;
  }

  event.preventDefault();
  openExternal(value);
}

function createWindow(url = APP_URL) {
  const window = new BrowserWindow({
    width: 1440,
    height: 900,
    minWidth: 900,
    minHeight: 600,
    title: "God's Firm Ltd",
    icon: path.join(__dirname, "logo.ico"),
    autoHideMenuBar: true,
    show: false,
    webPreferences: {
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
    },
  });

  window.once("ready-to-show", () => window.show());

  window.webContents.on("will-navigate", handleNavigation);
  window.webContents.on("will-redirect", handleNavigation);
  window.webContents.setWindowOpenHandler(({ url: targetUrl }) => {
    if (isAppUrl(targetUrl)) {
      createWindow(targetUrl);
    } else {
      openExternal(targetUrl);
    }

    return { action: "deny" };
  });

  void window.loadURL(url).catch((error) => {
    console.error("Could not load God's Firm Ltd:", error);
  });
}

app.whenReady().then(() => {
  app.setName("God's Firm Ltd");
  createWindow();

  app.on("activate", () => {
    if (BrowserWindow.getAllWindows().length === 0) {
      createWindow();
    }
  });
}).catch((error) => {
  console.error("Could not start God's Firm Ltd:", error);
  app.quit();
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin") {
    app.quit();
  }
});
