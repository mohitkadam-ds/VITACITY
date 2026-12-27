import time

import requests
import RPi.GPIO as GPIO

API_URL = "http://<LOCAL_IP>/VITACITY/api/get_slot_status.php"
POLL_SECONDS = 2

STATUS_TO_PIN = {
    "GREEN": 17,
    "YELLOW": 22,
    "ORANGE": 22,  # Uses yellow LED pin when API returns ORANGE.
    "RED": 27,
}


def setup_gpio():
    GPIO.setmode(GPIO.BCM)
    GPIO.setwarnings(False)
    for pin in {17, 22, 27}:
        GPIO.setup(pin, GPIO.OUT)
        GPIO.output(pin, GPIO.LOW)


def turn_off_all():
    for pin in {17, 22, 27}:
        GPIO.output(pin, GPIO.LOW)


def fetch_status(session):
    try:
        response = session.get(API_URL, timeout=3)
        response.raise_for_status()
        status = response.text.strip().upper()
        if status in STATUS_TO_PIN:
            return status
        print(f"Invalid status '{status}', falling back to GREEN")
        return "GREEN"
    except requests.RequestException as exc:
        print(f"Network/API error: {exc}")
        return None


def apply_status(status):
    turn_off_all()
    GPIO.output(STATUS_TO_PIN[status], GPIO.HIGH)


def main():
    setup_gpio()
    last_status = None
    session = requests.Session()

    try:
        while True:
            status = fetch_status(session)
            if status is not None:
                apply_status(status)
                last_status = status
                print(f"Current status: {status}")
            else:
                print(f"Keeping last status: {last_status or 'NONE'}")

            time.sleep(POLL_SECONDS)
    except KeyboardInterrupt:
        print("Stopping LED controller.")
    finally:
        turn_off_all()
        GPIO.cleanup()
        session.close()


if __name__ == "__main__":
    main()

