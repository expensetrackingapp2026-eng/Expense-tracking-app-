Add-Type -AssemblyName System.Drawing
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path

function New-Canvas([int]$w, [int]$h) {
    $bmp = New-Object System.Drawing.Bitmap($w, $h)
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.Clear([System.Drawing.Color]::White)
    $g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::AntiAlias
    return @($bmp, $g)
}

# --- Receipt image with extractable fields ---
$bmp, $g = New-Canvas 560 640
$fontTitle = New-Object System.Drawing.Font('Arial', 20, [System.Drawing.FontStyle]::Bold)
$font = New-Object System.Drawing.Font('Arial', 15)
$brush = [System.Drawing.Brushes]::Black
$today = Get-Date -Format 'yyyy-MM-dd'

$lines = @(
    @{ t = 'GREEN GROCERS'; f = $fontTitle },
    @{ t = '12 MG Road, Bengaluru 560001'; f = $font },
    @{ t = 'Tax Invoice'; f = $font },
    @{ t = "Date: $today"; f = $font },
    @{ t = 'Milk 1L            Rs. 60.00'; f = $font },
    @{ t = 'Bread              Rs. 45.00'; f = $font },
    @{ t = 'Eggs (6 pcs)       Rs. 120.00'; f = $font },
    @{ t = '--------------------------------'; f = $font },
    @{ t = 'TOTAL              Rs. 225.00'; f = $fontTitle },
    @{ t = 'Thank you for shopping!'; f = $font }
)
$y = 30
foreach ($l in $lines) {
    $g.DrawString($l.t, $l.f, $brush, 25, $y)
    $y += ($l.f.Size + 16)
}
$g.Dispose()
$bmp.Save((Join-Path $dir 'receipt_test.png'), [System.Drawing.Imaging.ImageFormat]::Png)
$bmp.Dispose()
Set-Content -Path (Join-Path $dir 'receipt_test.date.txt') -Value $today

# --- Blank image (no text) ---
$bmp2, $g2 = New-Canvas 400 300
$g2.Dispose()
$bmp2.Save((Join-Path $dir 'blank_test.png'), [System.Drawing.Imaging.ImageFormat]::Png)
$bmp2.Dispose()

# --- Non-image file ---
Set-Content -Path (Join-Path $dir 'not_an_image.txt') -Value 'This is a plain text file, not an image.'

Write-Output "Generated: receipt_test.png, blank_test.png, not_an_image.txt"
