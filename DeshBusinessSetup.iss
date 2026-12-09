; God's Firm Ltd Setup Script for Inno Setup
; Compile with Inno Setup Compiler (ISCC) to produce GodsFirmLtdSetup.exe
; Download Inno Setup: https://jrsoftware.org/isinfo.php
; Command: iscc DeshBusinessSetup.iss

[Setup]
AppName=God's Firm Ltd
AppVersion=1.0
DefaultDirName={commonpf}\God's Firm Ltd
DefaultGroupName=God's Firm Ltd
AllowNoIcons=yes
LicenseFile=
OutputDir=.
OutputBaseFilename=GodsFirmLtdSetup
Compression=lzma
SolidCompression=yes

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "Create a &desktop shortcut"; GroupDescription: "Additional icons:"; Flags: unchecked

[Files]
; Copy the launcher batch file to the install directory
Source: "C:\laragon\www\desh_business\start_desh_business.bat"; DestDir: "{app}"; Flags: ignoreversion
; Copy the logo for use as shortcut icon
Source: "C:\laragon\www\desh_business\logo.ico"; DestDir: "{app}"; Flags: ignoreversion

[Icons]
Name: "{group}\God's Firm Ltd"; Filename: "{app}\start_desh_business.bat"; IconFilename: "{app}\logo.ico"; IconIndex: 0
Name: "{group}\God's Firm Ltd Website"; Filename: "http://localhost/worker/sales.php"; IconFilename: "{app}\logo.ico"; IconIndex: 0
Name: "{commondesktop}\God's Firm Ltd"; Filename: "{app}\start_desh_business.bat"; Tasks: desktopicon; IconFilename: "{app}\logo.ico"; IconIndex: 0

[Run]
Filename: "{app}\start_desh_business.bat"; Description: "Launch God's Firm Ltd (HTTPS)"; Flags: nowait postinstall skipifsilent

[Code]
function InitializeSetup(): Boolean;
begin
  Result := True;
end;
