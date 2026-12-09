!macro customInstall
  SetRegView 64
  ReadRegDWORD $0 HKLM "SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64" "Installed"
  SetRegView 32

  IntCmp $0 1 vcRuntimeInstalled
  DetailPrint "Installing Microsoft Visual C++ 2015-2022 Redistributable (x64)..."
  ExecWait '"$INSTDIR\resources\VC_redist.x64.exe" /install /quiet /norestart' $1
  IntCmp $1 0 vcRuntimeInstalled
  IntCmp $1 3010 vcRuntimeInstalled

  MessageBox MB_ICONSTOP "The Microsoft Visual C++ runtime could not be installed (error $1). God's Firm Ltd setup cannot continue."
  Abort

vcRuntimeInstalled:
!macroend
