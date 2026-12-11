@echo off
rem Builds CyberAgent.exe with the C# compiler that ships with Windows (no downloads needed).
set CSC=%WINDIR%\Microsoft.NET\Framework64\v4.0.30319\csc.exe
"%CSC%" /nologo /target:winexe /out:CyberAgent.exe /r:System.ServiceProcess.dll /r:System.Windows.Forms.dll /r:System.Drawing.dll /r:System.Web.Extensions.dll /r:System.Core.dll CyberAgent.cs
if errorlevel 1 (echo BUILD FAILED) else (echo Built CyberAgent.exe)
