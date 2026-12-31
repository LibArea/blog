// Встроенная маленькая PNG-фикстура (favicon 32×32), чтобы не зависеть от файлов вне теста.
const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAYAAABzenr0AAAAuUlEQVR4AeyUsRHCMAxFv9wDizAJw4RVkmVYhEmSnhgainBn6Uuck0a++4UtnfX8bbmchlc9UgUHjwRIB9IB2oFlKmDl6WwawLOpJzcEcBlWaOoOUAXQ1B3AU8DKDV0B5GNBQwKxam7iIYBlFLQ0TzsAbI7w5yTkwPm+QpOHKQTgKWDlJkDIgXks0HS78p0QAmh8Afiug6+PEID1sDxxGkBru9/Y41lpBhqA3tGZmADpQDrQ3QGrK98AAAD//xdlAy8AAAAGSURBVAMAD4CrIQ6uFcQAAAAASUVORK5CYII=';

function pngUpload(name) {
  return {
    name,
    mimeType: 'image/png',
    buffer: Buffer.from(PNG_BASE64, 'base64'),
  };
}

module.exports = { pngUpload };
