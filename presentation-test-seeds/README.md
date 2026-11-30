# Presentation Test Data

Ito ang pang-demo na data para makita sa system ang maraming employees, analytics entries, evaluation histories, at career movements.

## Paano i-import

1. Sa XAMPP, i-start ang **MySQL**.
2. Sa phpMyAdmin, i-**Export** muna ang `raquel_hrms` kung may data kang gustong itago. **Mabubura at gagawing fresh** ang database na ito sa import.
3. Buksan ang **PowerShell** at i-paste ito:

```powershell
cd C:\xampp\htdocs\Raquel_HRD
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\presentation-test-seeds\import-fresh.ps1
```

Hintayin matapos. Kapag may error, huminto at ipadala sa akin ang eksaktong error message. Kapag natapos, lahat ng `failures` sa validation output ay dapat **0**.

## Pagkatapos ng import

Buksan ang HR Manager portal at tingnan ang **Analytics** at **Evaluation History**. Dapat may demo records na. Ang import ay para sa `raquel_hrms`, ang database na gamit ng app sa `config/database.php`.

Sample Employee Portal login:

```text
Username: demo.it-p01
Password: DemoHRMS!2026
```

Sa unang login, maaaring hilingin ng system na palitan ang demo password.

## Ano ang kasama

- 45 fictional employees sa 12 departments
- Employee Portal accounts at complete employee profiles
- Initial, Final, at Annual evaluation histories, kasama ang 360 ratings
- Career movements at data para sa analytics

Walang Quarterly demo evaluations dahil disabled muna ang Quarterly workflow.
